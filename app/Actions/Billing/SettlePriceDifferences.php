<?php

namespace App\Actions\Billing;

use App\Models\Billing\Invoice;
use App\Models\Billing\PriceAdjustment;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Services\Billing\BillingSteps;
use App\Services\Billing\PriceDifferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Settles what a back-dated rate changes on issued bills (tariff.retro;
 * owner, 2027-01-01). Applied, more goes on the customer's next bill, less is
 * a credit note on the bill itself, and more of a customer without a next
 * bill is waived. Less than is still due stays as it is until there are
 * refunds (Phase 9). Waived, it is forgone with a reason.
 *
 * @phpstan-type Outcome array{next_bill: int, credited: int, waived: int, left: int}
 */
final class SettlePriceDifferences
{
    public function __construct(
        private readonly PriceDifferences $differences,
        private readonly ManageCreditNotes $notes,
        private readonly BillingSteps $steps,
    ) {}

    /**
     * @param  array<int, numeric-string>  $amounts  what the user saw for each invoice line
     * @param  'apply'|'waive'  $decision
     * @return Outcome
     *
     * @throws ValidationException when one is no longer that amount
     */
    public function settle(Building $building, Organization $vendor, array $amounts, string $decision, ?string $reason): array
    {
        return DB::transaction(function () use ($building, $vendor, $amounts, $decision, $reason): array {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $open = $this->differences->open($building, Invoice::query()->billedBy($building, $vendor->id))->keyBy('invoice_line_id');
            $outcome = ['next_bill' => 0, 'credited' => 0, 'waived' => 0, 'left' => 0];
            foreach ($amounts as $lineId => $amount) {
                $found = $open->get($lineId);
                if ($found === null || bccomp($found->amount, $amount, 2) !== 0) {
                    $this->steps->refuse('differences', 'differences_changed');
                }
                $outcome[$this->one($building, $found, $decision, $reason)]++;
            }

            return $outcome;
        });
    }

    /**
     * Forgoes one that waits for the next bill.
     *
     * @throws ValidationException when it is decided already, or on an approved bill
     */
    public function waive(Building $building, PriceAdjustment $adjustment, string $reason): void
    {
        DB::transaction(function () use ($building, $adjustment, $reason): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = PriceAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            $this->steps->allow($building, 'tariff_retro_adjustments', $locked->status, 'waived', $reason);
            if (DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
                ->where('invoice_lines.id', $locked->adjustment_invoice_line_id)->where('invoices.status', '<>', 'void')->exists()) {
                $this->steps->refuse('status', 'difference_on_bill');
            }
            $locked->transitionTo('waived', $reason);
        });
    }

    /** @return 'next_bill'|'credited'|'waived'|'left' */
    private function one(Building $building, stdClass $found, string $decision, ?string $reason): string
    {
        $outcome = $decision === 'waive' ? 'waive' : $found->outcome;
        if ($outcome === 'above_due') {
            return 'left';
        }

        $adjustment = new PriceAdjustment;
        $adjustment->forceFill([
            'building_id' => $building->id, 'original_invoice_line_id' => $found->invoice_line_id, 'tariff_version_id' => $found->tariff_version_id,
            'segment_from' => $found->segment_from, 'segment_to' => $found->segment_to, 'quantity' => $found->quantity,
            'billed_amount' => $found->billed_amount, 'recalculated_amount' => $found->recalculated_amount,
            'difference' => $found->difference, 'charge_difference' => $found->charge_difference,
        ]);
        if ($outcome === 'credit') {
            $invoice = Invoice::query()->whereKey($found->invoice_id)->firstOrFail();
            $note = $this->notes->raise($building, $invoice, bcmul($found->amount, '-1', 2), $reason ?? __('billing.rate_lowered'));
            $this->notes->move($building, $note, 'approved', null);
            $adjustment->forceFill(['credit_note_id' => $note->id])->save();
            $adjustment->transitionTo('applied');

            return 'credited';
        }

        $adjustment->save();
        if ($outcome === 'next_bill') {
            return 'next_bill';
        }
        $adjustment->refresh()->transitionTo('waived', $reason ?? __('billing.no_next_bill'));

        return 'waived';
    }
}
