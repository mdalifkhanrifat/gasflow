<?php

namespace App\Models\Buildings;

use App\Models\Billing\BillingCycle;
use App\Models\Billing\BillingSetting;
use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use App\Models\Metering\Meter;
use App\Models\Metering\ReadingPeriod;
use App\Models\Organizations\Organization;
use App\Models\Supply\GasSupplyReceipt;
use App\Models\Supply\SupplyChange;
use App\Models\Tariffs\ChargeRule;
use App\Models\Tariffs\TariffVersion;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * An apartment building (design 01 §4.1). Owned by its tenant organization;
 * other organizations work in it through an active access grant. Row-level
 * security shows a request only the buildings its context organization may
 * access. URLs and the API use public_id, never id.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tenant_organization_id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property string|null $city
 * @property string|null $district
 * @property string $country_code
 * @property string $timezone
 * @property string $currency
 * @property string $billing_mode authorized_meter_billing / internal_cost_allocation
 * @property string|null $utility_account_reference the gas vendor's account number
 * @property string $status draft / active / suspended / archived (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 */
class Building extends Model
{
    use HasLifecycle, HasPublicId, SoftDeletes;

    /** @return BelongsTo<Organization, $this> */
    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    /** @return HasMany<Flat, $this> */
    public function flats(): HasMany
    {
        return $this->hasMany(Flat::class);
    }

    /** @return HasMany<Meter, $this> */
    public function meters(): HasMany
    {
        return $this->hasMany(Meter::class);
    }

    /** @return HasMany<ReadingPeriod, $this> */
    public function readingPeriods(): HasMany
    {
        return $this->hasMany(ReadingPeriod::class);
    }

    /** @return HasMany<PipelineZone, $this> */
    public function pipelineZones(): HasMany
    {
        return $this->hasMany(PipelineZone::class);
    }

    /** @return HasMany<SetupTask, $this> */
    public function setupTasks(): HasMany
    {
        return $this->hasMany(SetupTask::class);
    }

    /** @return HasMany<BuildingOwnership, $this> */
    public function ownerships(): HasMany
    {
        return $this->hasMany(BuildingOwnership::class);
    }

    /** @return HasMany<BuildingVendorAssignment, $this> */
    public function vendorAssignments(): HasMany
    {
        return $this->hasMany(BuildingVendorAssignment::class);
    }

    /** @return HasMany<GasSupplyReceipt, $this> */
    public function gasSupplyReceipts(): HasMany
    {
        return $this->hasMany(GasSupplyReceipt::class);
    }

    /** @return HasMany<SupplyChange, $this> */
    public function supplyChanges(): HasMany
    {
        return $this->hasMany(SupplyChange::class);
    }

    /** @return HasMany<TariffVersion, $this> */
    public function tariffVersions(): HasMany
    {
        return $this->hasMany(TariffVersion::class);
    }

    /** @return HasMany<ChargeRule, $this> */
    public function chargeRules(): HasMany
    {
        return $this->hasMany(ChargeRule::class);
    }

    /** @return HasMany<BillingCycle, $this> */
    public function billingCycles(): HasMany
    {
        return $this->hasMany(BillingCycle::class);
    }

    /** @return HasMany<BillingSetting, $this> */
    public function billingSettings(): HasMany
    {
        return $this->hasMany(BillingSetting::class);
    }

    /**
     * The building the request's user may change (BuildingPolicy::update()).
     */
    public static function changeable(string $publicId): self
    {
        return self::allowing('update', $publicId);
    }

    /**
     * The building in which the request's user has an ability of
     * BuildingPolicy, or a 404: one they may only read gets the answer of an
     * unknown one.
     */
    public static function allowing(string $ability, string $publicId): self
    {
        $building = self::query()->live()->where('public_id', $publicId)->first();

        if ($building === null || Gate::denies($ability, $building)) {
            throw (new ModelNotFoundException)->setModel(self::class);
        }

        return $building;
    }

    /**
     * The gas companies named on its supply changes and on the receipts the
     * request's organization may read.
     *
     * @return list<string>
     */
    public function gasSuppliers(): array
    {
        $receipts = $this->gasSupplyReceipts()->live()->toBase()->select('upstream_supplier_name as name');

        /** @var list<string> */
        return $this->supplyChanges()->live()->whereNotNull('supplier_name')->toBase()->select('supplier_name as name')
            ->union($receipts)->orderBy('name')->pluck('name')->all();
    }

    /** When something happened here on that day: now for today, noon for an earlier one. */
    public function momentOn(string $day): CarbonInterface
    {
        return $day === now($this->timezone)->toDateString() ? now()->startOfSecond() : Carbon::parse("{$day} 12:00", $this->timezone)->utc();
    }

    /**
     * Buildings the organization may work in: its own, or under an active
     * grant in force today (the database rule organization_can_access_building()).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function accessibleBy(Builder $query, int $organizationId): void
    {
        $query->whereRaw('organization_can_access_building(?, buildings.id)', [$organizationId]);
    }

    /**
     * Buildings the request's user may read: accessible to the organization,
     * in any status, where the user holds building.view (an organization role
     * counts in every building, a building role only in its own).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, int $organizationId): void
    {
        $query->live()
            ->accessibleBy($organizationId)
            ->whereRaw("app_current_user_has_permission('building.view', buildings.id)");
    }
}
