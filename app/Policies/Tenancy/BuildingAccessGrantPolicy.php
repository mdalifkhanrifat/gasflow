<?php

namespace App\Policies\Tenancy;

use App\Models\Tenancy\BuildingAccessGrant;
use App\Models\User;
use App\Services\Tenancy\TenantContext;

/**
 * The grants of the request's organization, as the building's owner or as
 * the grantee (building_access.view). Only the owner grants
 * (building_access.grant) and revokes (building_access.revoke); a grant of
 * another organization is out of reach whatever the user holds there.
 */
final class BuildingAccessGrantPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('building_access.view');
    }

    public function create(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('building_access.grant');
    }

    public function revoke(User $user, BuildingAccessGrant $grant): bool
    {
        return $grant->building_owner_organization_id === $this->tenant->organization()?->id
            && $user->can('building_access.revoke');
    }
}
