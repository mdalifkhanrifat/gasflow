<?php

namespace App\Models\Tariffs;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A gas vendor's rate for a building from a day on (design 01 §5.2, V7.61).
 * Drafted, then approved; from then on only its last day changes, when the
 * next rate is approved. A rate withdrawn is retired and prices no day.
 * Reached through its building: BuildingPolicy::viewTariffs() and
 * manageTariffs(). Written by ManageTariffs.
 *
 * @property int $id
 * @property int $building_id
 * @property int $vendor_organization_id
 * @property int $building_vendor_assignment_id the assignment in force on effective_from
 * @property string $tariff_code always CODE for now
 * @property int $version_no
 * @property string $name
 * @property string|null $customer_category null: every customer
 * @property string $unit one of Meter::UNITS
 * @property string $rate
 * @property string $currency
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to the last day; null: until the next rate
 * @property string|null $approval_reference
 * @property string $status draft / approved / active / retired (status_definitions)
 * @property int|null $approved_by filled in by the database
 * @property Carbon|null $approved_at filled in by the database
 */
class TariffVersion extends Model
{
    use HasLifecycle;

    /** One rate for everyone in a building: two codes would be two prices for the same days. */
    public const string CODE = 'GAS';

    /** Statuses that price a day. */
    public const array PRICING = ['approved', 'active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date', 'approved_at' => 'datetime'];
    }

    /** @param  Builder<static>  $query */
    #[Scope]
    protected function ofVendor(Builder $query, ?int $organizationId): void
    {
        $query->live()->where('vendor_organization_id', $organizationId);
    }

    /**
     * Those the organization may read in the building: every one for the
     * building's owner, its own for a vendor.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->live()->when($building->tenant_organization_id !== $organizationId,
            fn (Builder $own) => $own->where('vendor_organization_id', $organizationId));
    }

    /**
     * Those that priced any of the days (Y-m-d).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function pricedBetween(Builder $query, string $from, string $to): void
    {
        $query->whereIn('status', self::PRICING)->where('effective_from', '<=', $to)
            ->where(fn (Builder $end) => $end->whereNull('effective_to')->orWhere('effective_to', '>=', $from));
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
