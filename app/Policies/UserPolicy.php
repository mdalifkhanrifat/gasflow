<?php

namespace App\Policies;

use App\Models\Tenancy\OrganizationMembership;
use App\Models\User;
use App\Services\Tenancy\TenantContext;

/**
 * What one user may do to another user's account. Accounts change only by
 * their own user (V7.32, D65-3); the one exception is the two-factor reset.
 */
final class UserPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * The platform super admin resets the two-factor sign-in of a user who
     * lost every second factor (D64-3, D65-5): with the permission, with
     * two-factor on themselves, never their own, and only for a user they
     * created or a member of the organization they are switched into.
     */
    public function resetTwoFactor(User $actor, User $target): bool
    {
        return $actor->can('platform.two_factor_reset')
            && $actor->mfa_enabled
            && $target->id !== $actor->id
            && ($target->created_by === $actor->id || $this->isMemberOfTheContext($target));
    }

    private function isMemberOfTheContext(User $target): bool
    {
        $organization = $this->tenant->organization();

        return $organization !== null && OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $target->id)
            ->exists();
    }
}
