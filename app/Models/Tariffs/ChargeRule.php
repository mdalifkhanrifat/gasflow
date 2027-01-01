<?php

namespace App\Models\Tariffs;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * What an organization adds to its gas bills in a building, such as a
 * monthly service charge (V7.61). Drafted, then active; from then on only its
 * last day changes. Seen by that organization and the building's owner.
 * Reached through its building: BuildingPolicy::viewTariffs() and
 * manageTariffs(). Written by ManageChargeRules.
 *
 * @property int $id
 * @property int $building_id
 * @property int $organization_id who collects it
 * @property string $billing_mode
 * @property string $charge_code
 * @property string $name
 * @property string $calculation_type one of CALCULATIONS
 * @property string $amount money, or a percentage of the gas charge
 * @property string $currency
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to the last day; null: open-ended
 * @property string $status draft / active / retired (status_definitions)
 */
class ChargeRule extends Model
{
    use HasLifecycle, SoftDeletes;

    public const array CALCULATIONS = ['fixed_per_invoice', 'per_unit', 'percentage'];

    protected $table = 'building_charge_rules';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date'];
    }

    /** @param  Builder<static>  $query */
    #[Scope]
    protected function ofOrganization(Builder $query, ?int $organizationId): void
    {
        $query->live()->where('organization_id', $organizationId);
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
            fn (Builder $own) => $own->where('organization_id', $organizationId));
    }
}
