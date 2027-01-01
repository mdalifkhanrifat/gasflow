<?php

namespace App\Models\Billing;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use App\Models\Organizations\Organization;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The days of a building billed at once in one stream, closed by a reading
 * period (V7.22, V7.62). Its invoices follow its steps. Reached through its
 * building: BuildingPolicy::viewBilling() and manageBilling(). Written by
 * CalculateBills.
 *
 * @property int $id
 * @property int $building_id
 * @property int $reading_period_id
 * @property int $billing_setting_id
 * @property int $period_year of its last day, as period_month
 * @property int $period_month
 * @property string $billing_mode one of the streams of BillingSetting
 * @property int|null $vendor_organization_id who bills in it, when that is a gas vendor
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property Carbon $due_on
 * @property string $status draft / calculating / review / approved / issued / locked / cancelled (status_definitions)
 * @property Carbon|null $generated_at last calculated
 * @property Carbon|null $locked_at
 * @property string|null $vendor_name with withBills()
 * @property int|null $invoices_count with withBills(), as the next one
 * @property string|null $invoices_sum_total
 */
class BillingCycle extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'due_on' => 'date', 'generated_at' => 'datetime', 'locked_at' => 'datetime'];
    }

    /**
     * Those in which the gas vendor bills, while they stand.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function ofVendor(Builder $query, Organization $vendor): void
    {
        $query->live()->where('billing_mode', BillingSetting::VENDOR_BILLING)->where('vendor_organization_id', $vendor->id)->where('status', '<>', 'cancelled');
    }

    /**
     * Every vendor cycle the organization may read, cancelled ones too: its
     * own, or all of them in its own building. With the number and sum of its
     * invoices, void ones apart.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withBills(Builder $query, Building $building, ?int $organizationId): void
    {
        $standing = fn (Builder $invoices) => self::onlyStanding($invoices, $building, $organizationId);
        $query->live()->where('billing_mode', BillingSetting::VENDOR_BILLING)
            ->when($building->tenant_organization_id !== $organizationId, fn (Builder $cycles) => $cycles->where('vendor_organization_id', $organizationId))
            ->addSelect(['billing_cycles.*', DB::raw('(select v.name from gas_vendor_directory() v where v.id = billing_cycles.vendor_organization_id) as vendor_name')])
            ->withCount(['invoices' => $standing])->withSum(['invoices' => $standing], 'total');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** @param  Builder<Invoice>  $invoices */
    private static function onlyStanding(Builder $invoices, Building $building, ?int $organizationId): void
    {
        $invoices->readableIn($building, $organizationId)->where('status', '<>', 'void');
    }
}
