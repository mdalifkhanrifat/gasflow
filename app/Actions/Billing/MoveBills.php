<?php

namespace App\Actions\Billing;

use App\Models\Billing\BillingCycle;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLine;
use App\Models\Billing\PriceAdjustment;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Services\Billing\BillingSteps;
use App\Services\Lifecycle\LifecycleWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Takes the bills of a month on, whole cycles at a time: approved, issued,
 * locked, back to review or cancelled; the vendor's invoices go with their
 * cycle. One invoice alone is only voided, before it is issued (owner,
 * 2027-01-01). Each move asks for its permission (status_transitions). The
 * database holds the steps and checks the bills again on approval (V7.62).
 * The price differences on them go along (V7.65): tied to their line on
 * approval, applied on issue.
 */
final class MoveBills
{
    private const string CYCLE = 'billing_cycles';

    private const string INVOICE = 'invoices';

    public function __construct(private readonly BillingSteps $steps) {}

    /**
     * @throws ValidationException when the cycle may not move there, or the reason is missing
     */
    public function moveCycle(Building $building, BillingCycle $cycle, Organization $vendor, string $status, ?string $reason): void
    {
        DB::transaction(function () use ($building, $cycle, $vendor, $status, $reason): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $building->billingCycles()->ofVendor($vendor)->lockForUpdate()->findOrFail($cycle->id);
            $this->steps->allow($building, self::CYCLE, $locked->status, $status, $reason);

            match ($status) {
                'approved' => $this->approve($building, $locked, $vendor),
                'issued' => $this->issue($building, $locked, $vendor),
                'cancelled' => $this->voidAll($building, $locked, $vendor, $reason),
                default => null,
            };
            $locked->transitionTo($status, $reason);
        });
    }

    /**
     * @throws ValidationException once it is issued, or the reason is missing
     */
    public function voidInvoice(Building $building, Invoice $invoice, ?string $reason): void
    {
        DB::transaction(function () use ($building, $invoice, $reason): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->steps->allow($building, self::INVOICE, $locked->status, 'void', $reason);
            $locked->transitionTo('void', $reason);
        });
    }

    private function approve(Building $building, BillingCycle $cycle, Organization $vendor): void
    {
        Gate::authorize('invoice.approve', $building);
        if ($this->standing($cycle, $vendor)->doesntExist()) {
            $this->steps->refuse('status', 'cycle_empty');
        }
        $drafts = $this->standing($cycle, $vendor)->where('status', 'draft');
        // A rate approved, or withdrawn, since they were calculated (V7.65).
        if ((clone $drafts)->whereRaw('not invoice_rates_stand(id)')->exists()) {
            $this->steps->refuse('status', 'rates_changed');
        }
        $this->tieDifferences($cycle, $vendor);
        $drafts->update(['status' => 'approved']);
    }

    /**
     * Due at the end of the cycle's due day, or of today when that has passed.
     */
    private function issue(Building $building, BillingCycle $cycle, Organization $vendor): void
    {
        $today = now($building->timezone)->toDateString();
        $dueAt = Carbon::parse(max($cycle->due_on->toDateString(), $today), $building->timezone)->endOfDay()->startOfSecond()->utc();
        if ($this->standing($cycle, $vendor)->where('status', 'approved')->update(['status' => 'issued', 'due_at' => $dueAt]) === 0) {
            $this->steps->refuse('status', 'cycle_empty');
        }
        PriceAdjustment::query()->where('status', 'pending')->whereIn('adjustment_invoice_line_id', $this->differenceLines($cycle, $vendor, 'issued')->select('id'))
            ->update(['status' => 'applied']);
    }

    /**
     * Each line that bills a price difference names the one it was made for;
     * that may be waived since, or on another month's bill.
     */
    private function tieDifferences(BillingCycle $cycle, Organization $vendor): void
    {
        foreach ($this->differenceLines($cycle, $vendor, 'draft')->get(['id', 'line_total', 'calculation_snapshot']) as $line) {
            $difference = PriceAdjustment::query()->where('status', 'pending')->lockForUpdate()->find($line->retroAdjustmentId());
            if ($difference === null || InvoiceLine::query()->whereKey($difference->adjustment_invoice_line_id)
                ->whereHas('invoice', fn (Builder $invoice) => $invoice->where('status', '<>', 'void'))->exists()) {
                $this->steps->refuse('status', 'differences_changed_since');
            }
            $difference->forceFill(['adjustment_invoice_line_id' => $line->id])->save();
        }
    }

    /** @return Builder<InvoiceLine> */
    private function differenceLines(BillingCycle $cycle, Organization $vendor, string $status): Builder
    {
        return InvoiceLine::query()->live()->where('line_type', 'retro_adjustment')
            ->whereIn('invoice_id', $this->standing($cycle, $vendor)->where('status', $status)->select('id'));
    }

    private function voidAll(Building $building, BillingCycle $cycle, Organization $vendor, ?string $reason): void
    {
        Gate::authorize('invoice.void', $building);
        LifecycleWrite::withReason(DB::connection(), $reason, fn () => $this->standing($cycle, $vendor)->update(['status' => 'void']));
    }

    /** @return HasMany<Invoice, BillingCycle> */
    private function standing(BillingCycle $cycle, Organization $vendor): HasMany
    {
        return $cycle->invoices()->where('gas_vendor_organization_id', $vendor->id)->where('status', '<>', 'void');
    }
}
