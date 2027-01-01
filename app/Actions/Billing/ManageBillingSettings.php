<?php

namespace App\Actions\Billing;

use App\Models\Billing\BillingSetting;
use App\Models\Buildings\Building;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Decides how often a building's gas vendor bills it (tariff.approve). The
 * database keeps a setting as written, and out of the days already billed.
 *
 * @phpstan-type Schedule array{effective_from: string, frequency: string, cycle_start_day?: int, second_start_day?: int|null, due_after_days?: int}
 */
final class ManageBillingSettings
{
    /**
     * @param  Schedule  $details  validated by StoreBillingSettingRequest
     *
     * @throws ValidationException when one starts that day already, or the day is billed
     */
    public function add(Building $building, array $details): BillingSetting
    {
        return DB::transaction(function () use ($building, $details): BillingSetting {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            if ($this->settings($building)->where('effective_from', $details['effective_from'])->exists()) {
                throw ValidationException::withMessages(['effective_from' => __('tariffs.schedule_taken')]);
            }
            $billedUntil = $this->billedUntil($building);
            if ($billedUntil !== null && $details['effective_from'] <= $billedUntil) {
                throw ValidationException::withMessages(['effective_from' => __('tariffs.schedule_billed', ['day' => $billedUntil])]);
            }
            $setting = new BillingSetting;
            $setting->forceFill([...$details, 'building_id' => $building->id, 'billing_mode' => BillingSetting::VENDOR_BILLING])->save();

            return $setting->refresh();
        });
    }

    /** @throws ValidationException when bills were made under it */
    public function remove(Building $building, BillingSetting $setting): void
    {
        DB::transaction(function () use ($building, $setting): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $billedUntil = $this->billedUntil($building);
            // The day after the last bill too: that setting shaped its end (V7.22).
            if ($billedUntil !== null && $setting->effective_from->copy()->subDay()->toDateString() <= $billedUntil) {
                throw ValidationException::withMessages(['setting' => __('tariffs.schedule_billed', ['day' => $billedUntil])]);
            }
            $setting->delete();
        });
    }

    private function billedUntil(Building $building): ?string
    {
        $day = DB::table('billing_cycles')->where('building_id', $building->id)->where('billing_mode', BillingSetting::VENDOR_BILLING)
            ->where('status', '<>', 'cancelled')->where('is_deleted', false)->max('ends_on');

        return is_string($day) ? $day : null;
    }

    /** @return Builder<BillingSetting> */
    private function settings(Building $building)
    {
        return $building->billingSettings()->live()->where('billing_mode', BillingSetting::VENDOR_BILLING)->getQuery();
    }
}
