<?php

namespace App\Actions\Billing;

use App\Models\Billing\BillingCycle;
use App\Models\Billing\BillingSetting;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Metering\ReadingPeriod;
use App\Models\Organizations\Organization;
use App\Services\Billing\Bill;
use App\Services\Billing\MonthlyBills;
use App\Services\Lifecycle\LifecycleWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes the bills of a month as drafts (billing.manage), exactly as
 * MonthlyBills shows them, and leaves their cycle in review. Calculated
 * again, a draft that still says the same stays; one that does not is voided
 * and made anew, and an approved invoice is never touched. The database
 * checks the bills again when they are approved (V7.62).
 *
 * @phpstan-type Outcome array{cycle: BillingCycle, drafted: int, voided: int}
 */
final class CalculateBills
{
    /** The columns of a code in an invoice number: two of 60 characters would not fit. */
    private const int CODE_LENGTH = 40;

    /**
     * @return Outcome
     *
     * @throws ValidationException when the month cannot be billed, or is already
     */
    public function start(Building $building, ReadingPeriod $period, Organization $vendor): array
    {
        return DB::transaction(function () use ($building, $period, $vendor): array {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $month = $this->month($building, $period, $vendor);
            if ($building->billingCycles()->ofVendor($vendor)->where('starts_on', '<=', $month->endsOn)->where('ends_on', '>=', $month->startsOn)->exists()) {
                $this->refuse('reading_period_id', 'cycle_exists');
            }
            if ($month->bills === []) {
                $this->refuse('reading_period_id', 'nothing_to_bill');
            }

            $cycle = new BillingCycle;
            $cycle->forceFill([
                'building_id' => $building->id, 'reading_period_id' => $period->id, 'billing_setting_id' => $month->settingId,
                'billing_mode' => BillingSetting::VENDOR_BILLING, 'vendor_organization_id' => $vendor->id, 'period_year' => $period->ends_on->year, 'period_month' => $period->ends_on->month,
                'starts_on' => $month->startsOn, 'ends_on' => $month->endsOn, 'due_on' => $month->dueOn,
            ])->save();
            $cycle->transitionTo('calculating');
            $outcome = $this->write($building, $cycle, $vendor, $month);
            $cycle->transitionTo('review');

            return $outcome;
        });
    }

    /**
     * @return Outcome
     *
     * @throws ValidationException once the cycle is approved or cancelled, or the month can no longer be billed
     */
    public function again(Building $building, BillingCycle $cycle, Organization $vendor): array
    {
        return DB::transaction(function () use ($building, $cycle, $vendor): array {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $building->billingCycles()->ofVendor($vendor)->lockForUpdate()->findOrFail($cycle->id);
            if ($locked->status !== 'review') {
                $this->refuse('cycle', 'cycle_not_in_review');
            }
            $period = $building->readingPeriods()->live()->findOrFail($locked->reading_period_id);

            return $this->write($building, $locked, $vendor, $this->month($building, $period, $vendor));
        });
    }

    private function month(Building $building, ReadingPeriod $period, Organization $vendor): MonthlyBills
    {
        $month = MonthlyBills::of($building, $period, $vendor);
        if ($month->blocker !== null) {
            $this->refuse('reading_period_id', "blocker_{$month->blocker}");
        }

        return $month;
    }

    /** @return Outcome */
    private function write(Building $building, BillingCycle $cycle, Organization $vendor, MonthlyBills $month): array
    {
        $bills = collect($month->bills)->keyBy(fn (Bill $bill): string => $bill->place());
        $outdated = [];
        $standing = $cycle->invoices()->where('gas_vendor_organization_id', $vendor->id)->where('status', '<>', 'void')->with('lines')->get();
        foreach ($standing as $invoice) {
            $bill = $bills->get($invoice->place());
            if ($invoice->status === 'draft' && ($bill === null || ! $invoice->says($bill))) {
                $outdated[] = $invoice->id;
            } else {
                $bills->forget($invoice->place());
            }
        }

        if ($outdated !== []) {
            LifecycleWrite::withReason(DB::connection(), __('billing.calculated_again'),
                fn () => Invoice::query()->whereKey($outdated)->update(['status' => 'void']));
        }
        $this->draft($building, $cycle, $vendor, array_values($bills->all()));
        $cycle->forceFill(['generated_at' => now()])->save();

        return ['cycle' => $cycle->refresh(), 'drafted' => $bills->count(), 'voided' => count($outdated)];
    }

    /** @param  list<Bill>  $bills */
    private function draft(Building $building, BillingCycle $cycle, Organization $vendor, array $bills): void
    {
        [$prefix, $number] = $this->lastNumber($building, $cycle, $vendor);
        foreach (array_chunk($bills, 500) as $chunk) {
            $invoices = [];
            $lines = [];
            foreach ($chunk as $bill) {
                $publicId = Str::lower((string) Str::ulid());
                $invoices[] = [
                    'public_id' => $publicId, 'invoice_no' => $prefix.str_pad((string) ++$number, 4, '0', STR_PAD_LEFT),
                    'building_id' => $building->id, 'billing_cycle_id' => $cycle->id, 'billing_mode' => $cycle->billing_mode, ...$bill->invoice,
                ];
                $lines[$publicId] = $bill->lines;
            }
            Invoice::query()->insert($invoices);

            $ids = Invoice::query()->whereIn('public_id', array_keys($lines))->pluck('id', 'public_id');
            DB::table('invoice_lines')->insert(array_merge(...array_map(
                fn (string $publicId): array => array_map(fn (array $line): array => ['invoice_id' => $ids[$publicId], ...$line], $lines[$publicId]),
                array_keys($lines),
            )));
        }
    }

    /**
     * Vendor, building and month, such as PADMA/PT1/202610/, and the last
     * number used with it. A code holds no slash and vendor codes are unique,
     * so no other vendor, whose invoices row-level security hides, shares it.
     *
     * @return array{string, int}
     */
    private function lastNumber(Building $building, BillingCycle $cycle, Organization $vendor): array
    {
        $prefix = sprintf('%s/%s/%d%02d/', Str::substr($vendor->code, 0, self::CODE_LENGTH), Str::substr($building->code, 0, self::CODE_LENGTH),
            $cycle->period_year, $cycle->period_month);
        // Two buildings of different owners may have the same code.
        DB::select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['invoice_no', $prefix]);

        return [$prefix, (int) Invoice::query()->whereRaw('starts_with(invoice_no, ?)', [$prefix])
            ->max(DB::raw("split_part(invoice_no, '/', 4)::int"))];
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __("billing.{$message}")]);
    }
}
