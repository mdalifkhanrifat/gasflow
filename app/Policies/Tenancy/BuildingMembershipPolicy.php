<?php

namespace App\Policies\Tenancy;

use App\Models\Tenancy\BuildingMembership;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The building memberships of the request's organization's own people
 * (D68-1): seen with building_membership.view and changed with
 * building_membership.assign, in the building of the row (an organization
 * role counts in every building, a building role only there).
 */
final class BuildingMembershipPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('building_membership.view');
    }

    public function update(User $user, BuildingMembership $buildingMembership): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null
            && DB::table('organization_memberships')
                ->where('id', $buildingMembership->organization_membership_id)
                ->where('organization_id', $organization->id)
                ->exists()
            && $buildingMembership->building !== null
            && $user->can('building_membership.assign', $buildingMembership->building);
    }
}
