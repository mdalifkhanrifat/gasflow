<?php

namespace App\Policies\Customers;

use App\Models\User;
use App\Services\Authorization\Permissions;
use App\Services\Tenancy\TenantContext;

/**
 * Customers belong to the context organization, not to a building, so a role
 * in any of its buildings counts for all of them (V7.44, D81).
 */
final class CustomerPolicy
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Permissions $permissions,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->holds($user, 'customer.view');
    }

    /**
     * Adds, changes and deletes them.
     */
    public function manage(User $user): bool
    {
        return $this->holds($user, 'customer.manage');
    }

    private function holds(User $user, string $code): bool
    {
        return $this->tenant->organization() !== null
            && $this->permissions->isFor($user)
            && $this->permissions->holdsInAnyBuilding($code);
    }
}
