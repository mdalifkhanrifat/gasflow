<?php

namespace App\Models\Billing;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * How often a building bills one stream from a day on, until the next row of
 * the stream (V7.22). Never changed once written: a change is a new row, and
 * a row no bill was made under can be removed. Reached through its building:
 * BuildingPolicy::viewTariffs() and decideTariffs(). Written by
 * ManageBillingSettings.
 *
 * @property int $id
 * @property int $building_id
 * @property string $billing_mode one of the streams below
 * @property Carbon $effective_from
 * @property string $frequency one of FREQUENCIES
 * @property int $cycle_start_day
 * @property int|null $second_start_day semi_monthly only
 * @property int $due_after_days
 * @property string $split_method
 */
class BillingSetting extends Model
{
    use HasLifecycle, SoftDeletes;

    /** The gas vendor bills the customers: the stream built first (owner, 2027-01-01). */
    public const string VENDOR_BILLING = 'authorized_meter_billing';

    public const array FREQUENCIES = ['monthly', 'semi_monthly', 'off'];

    protected $table = 'building_billing_settings';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'date'];
    }
}
