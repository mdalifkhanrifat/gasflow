<?php

namespace App\Policies\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use App\Models\User;
use App\Services\Tenancy\TenantContext;

/**
 * The members of the request's organization, with the permission; a user
 * always sees their own membership. A membership of another organization is
 * out of reach whatever the user holds there (D62-3).
 */
final class OrganizationMembershipPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('membership.view');
    }

    public function view(User $user, OrganizationMembership $membership): bool
    {
        return $this->isCurrent($membership) && ($membership->user_id === $user->id || $user->can('membership.view'));
    }

    public function create(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('membership.invite');
    }

    public function update(User $user, OrganizationMembership $membership): bool
    {
        return $this->isCurrent($membership) && $user->can('membership.update');
    }

    public function assignRole(User $user, OrganizationMembership $membership): bool
    {
        return $this->isCurrent($membership) && $user->can('membership.assign_role');
    }

    private function isCurrent(OrganizationMembership $membership): bool
    {
        return $membership->organization_id === $this->tenant->organization()?->id;
    }
}
