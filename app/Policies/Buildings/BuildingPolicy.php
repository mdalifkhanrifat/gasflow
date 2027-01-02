<?php

namespace App\Policies\Buildings;

use App\Models\Billing\BillingSetting;
use App\Models\Buildings\Building;
use App\Models\User;
use App\Services\Authorization\Permissions;
use App\Services\Subscriptions\Entitlements;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * A user works in a building the request's organization may access (its own,
 * or an active grant in force today) while they hold a permission there:
 * through an organization role, in every such building; through a building
 * role, only in that building (D62-3).
 */
final class BuildingPolicy
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Permissions $permissions,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * The buildings list: building.view in the organization or in any of its
     * buildings; the list itself leaves out the others.
     */
    public function viewAny(User $user): bool
    {
        return $this->tenant->organization() !== null
            && $this->permissions->isFor($user)
            && $this->permissions->holdsInAnyBuilding('building.view');
    }

    public function view(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->active()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $this->permissions->isFor($user)
            && $this->permissions->codes($building) !== [];
    }

    public function create(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('building.create');
    }

    /**
     * Only the owner's people change a building; a grantee reads it (D81-3).
     */
    public function update(User $user, Building $building): bool
    {
        return $building->tenant_organization_id === $this->tenant->organization()?->id
            && $user->can('building.update', $building);
    }

    /**
     * Its flats, in any status of the building: flat.view there.
     */
    public function viewFlats(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('flat.view', $building);
    }

    /**
     * The owner's people write the flats, and those of an organization
     * working there under a building_manager grant (D81-3).
     */
    public function manageFlats(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('flat.manage', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }

    /**
     * Who lives in its flats over time: occupancy.view there.
     */
    public function viewOccupancy(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('occupancy.view', $building);
    }

    /**
     * Written as the flats: the owner's people, and those of an organization
     * working there under a building_manager grant, each with its own
     * customers (V7.49).
     */
    public function manageOccupancy(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('occupancy.manage', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }

    /**
     * Its meters, where they sit and what happened to them: meter.view there.
     */
    public function viewMeters(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('meter.view', $building);
    }

    /**
     * Written as the flats: the owner's people, and those of an organization
     * working there under a building_manager grant (V7.52).
     */
    public function manageMeters(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('meter.manage', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }

    /**
     * Its reading periods, and the meters and readings of each: reading.view there.
     */
    public function viewReadings(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('reading.view', $building);
    }

    /**
     * Written where the meters are, with reading_period.manage. Approving,
     * locking and cancelling a period ask their own permission as well
     * (status_transitions).
     */
    public function manageReadingPeriods(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('reading_period.manage', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }

    /**
     * Its people submit readings, and those of an organization working there
     * under a building_manager or meter_reader grant (V7.52).
     */
    public function submitReadings(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('reading.submit', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager,meter_reader}')", [$organization->id, $building->id]);
    }

    /**
     * Decided where periods are written. A decision also changes the reading,
     * which the database asks reading.submit for.
     */
    public function approveReadings(User $user, Building $building): bool
    {
        return $this->decidesReadings($user, $building, 'meter_reading.approve');
    }

    /**
     * Replacing an approved reading, and approving one's own.
     */
    public function reviseReadings(User $user, Building $building): bool
    {
        return $this->decidesReadings($user, $building, 'meter_reading.revise');
    }

    /**
     * How its main meter compares with the others: reconciliation.view there.
     */
    public function viewReconciliation(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('reconciliation.view', $building);
    }

    /**
     * Made and decided where periods are written, with reconciliation.review.
     */
    public function reviewReconciliation(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('reconciliation.review', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }

    /**
     * Its owners and gas vendors over time: ownership.view there.
     */
    public function viewOwnership(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('ownership.view', $building);
    }

    /**
     * Only the owner's people write them, never a grantee (V7.44).
     */
    public function manageOwnership(User $user, Building $building): bool
    {
        return $building->tenant_organization_id === $this->tenant->organization()?->id
            && $user->can('ownership.manage', $building);
    }

    /**
     * The gas the user's organization bought for it: gas_supply.view there.
     */
    public function viewSupply(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('gas_supply.view', $building);
    }

    /**
     * What it paid: only those who write receipts, not vendor staff (owner, 2026-12-31).
     */
    public function viewSupplyCosts(User $user, Building $building): bool
    {
        return $user->can('gas_supply.record', $building);
    }

    /**
     * When the building got other gas: recorded by its own organization, never
     * a grantee, while its plan has module.billing (V7.66).
     */
    public function recordSupplyChanges(User $user, Building $building): bool
    {
        return $building->tenant_organization_id === $this->tenant->organization()?->id
            && $user->can('gas_supply.record', $building)
            && $this->entitlements->allows('module.billing', $building);
    }

    public function decideSupplyChanges(User $user, Building $building): bool
    {
        return $this->recordSupplyChanges($user, $building) && $user->can('supply_change.verify', $building);
    }

    /**
     * Written by a vendor of the building, while its plan has
     * module.gas_supply (V7.58).
     */
    public function manageSupply(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('gas_supply.record', $building)
            && $this->entitlements->allows('module.gas_supply', $building)
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $building->vendorAssignments()->live()->where('vendor_organization_id', $organization->id)
                ->whereIn('status', ['active', 'ended'])->exists();
    }

    /**
     * Its gas rates, charges and billing schedule: tariff.view there, for its
     * owner and the organizations that supply or supplied it (V7.61). The
     * lists show the owner every vendor's, a vendor only its own.
     */
    public function viewTariffs(User $user, Building $building): bool
    {
        return $this->readsPrices($user, $building, 'tariff.view');
    }

    /**
     * Drafted by the gas vendor that bills it, while its plan has module.billing.
     */
    public function manageTariffs(User $user, Building $building): bool
    {
        return $this->billsAsVendor($user, $building, 'tariff.manage');
    }

    /**
     * Decided there: charges ended, and the billing schedule, which has no draft.
     */
    public function decideTariffs(User $user, Building $building): bool
    {
        return $this->billsAsVendor($user, $building, 'tariff.approve');
    }

    /**
     * Its billing cycles and invoices: billing.view there, seen as its rates
     * (V7.62).
     */
    public function viewBilling(User $user, Building $building): bool
    {
        return $this->readsPrices($user, $building, 'billing.view');
    }

    /**
     * Previewed and drafted by a gas vendor of the building, while its plan has
     * module.billing; a former one still bills the days it supplied.
     */
    public function manageBilling(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('billing.manage', $building)
            && $this->entitlements->allows('module.billing', $building)
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $this->suppliesOrSupplied($organization->id, $building);
    }

    /**
     * The money from its customers, recorded by who bills them (V7.71).
     */
    public function recordPayments(User $user, Building $building): bool
    {
        return $user->can('payment.record', $building) && $this->manageBilling($user, $building);
    }

    /**
     * Give a customer a link to their bill: as managing the bills, on a plan
     * with guest links (V7.78).
     */
    public function linkBills(User $user, Building $building): bool
    {
        return $this->entitlements->allows('portal.guest_magic_link', $building) && $this->manageBilling($user, $building);
    }

    /**
     * Approved there; each further move has its own permission (MoveBills).
     */
    public function decideBilling(User $user, Building $building): bool
    {
        return $user->can('billing_cycle.approve', $building) && $this->manageBilling($user, $building);
    }

    /**
     * Its pipeline zones and setup tasks: setup.view there.
     */
    public function viewSetup(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && $user->can('setup.view', $building);
    }

    /**
     * Written as the flats (the owner's people, or under a building_manager
     * grant), in a building whose plan has module.system_setup (V7.44).
     */
    public function manageSetup(User $user, Building $building): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can('setup.manage', $building)
            && $this->entitlements->allows('module.system_setup', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }

    private function readsPrices(User $user, Building $building, string $permission): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can($permission, $building)
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && ($building->tenant_organization_id === $organization->id || $this->suppliesOrSupplied($organization->id, $building));
    }

    private function suppliesOrSupplied(int $organizationId, Building $building): bool
    {
        return $building->vendorAssignments()->live()->where('vendor_organization_id', $organizationId)
            ->whereIn('status', ['active', 'ended'])->exists();
    }

    private function billsAsVendor(User $user, Building $building, string $permission): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can($permission, $building)
            && $this->entitlements->allows('module.billing', $building)
            && Building::query()->accessibleBy($organization->id)->whereKey($building->id)->exists()
            && (bool) DB::scalar('select organization_collects_billing(?, ?, ?)', [$organization->id, $building->id, BillingSetting::VENDOR_BILLING]);
    }

    private function decidesReadings(User $user, Building $building, string $permission): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && $user->can($permission, $building)
            && $user->can('reading.submit', $building)
            && (bool) DB::scalar("select organization_holds_building_access(?, ?, '{building_manager}')", [$organization->id, $building->id]);
    }
}
