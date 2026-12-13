<?php

namespace App\Policies\Subscriptions;

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\User;
use App\Services\Tenancy\TenantContext;

/**
 * Who reads building subscriptions (design V7.37, D77): an organization's
 * holder of subscription.view reads those of the buildings it owns, in its
 * context; the platform reads every one with platform.subscription.view,
 * without a context. A grantee never sees them. Only the platform writes.
 */
final class BuildingSubscriptionPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('subscription.view');
    }

    /**
     * One subscription: the platform's reader, or the holder in the
     * organization that owns its building.
     */
    public function view(User $user, BuildingSubscription $subscription): bool
    {
        return $this->viewPlatform($user)
            || ($this->viewAny($user) && $subscription->building?->tenant_organization_id === $this->tenant->organization()?->id);
    }

    public function viewPlatform(User $user): bool
    {
        return $user->can('platform.subscription.view');
    }

    public function manage(User $user): bool
    {
        return $user->can('platform.subscription.manage');
    }
}
