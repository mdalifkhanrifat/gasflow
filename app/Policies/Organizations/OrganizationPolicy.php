<?php

namespace App\Policies\Organizations;

use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Tenancy\TenantContext;

/**
 * An organization is seen and edited only as the request's organization,
 * with the permission; creating one is a platform permission (D62-3).
 */
final class OrganizationPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function view(User $user, Organization $organization): bool
    {
        return $this->isCurrent($organization) && $user->can('organization.view');
    }

    public function create(User $user): bool
    {
        return $user->can('organization.create');
    }

    public function update(User $user, Organization $organization): bool
    {
        return $this->isCurrent($organization) && $user->can('organization.update');
    }

    private function isCurrent(Organization $organization): bool
    {
        return $organization->is($this->tenant->organization());
    }
}
