<?php

namespace App\Policies\Identity;

use App\Models\User;
use App\Services\Tenancy\TenantContext;

/**
 * Who is signed in to the request's organization (the Active users page,
 * D73-5): its open access sessions, for a holder of membership.view there.
 * Another member's session is ended by suspending the member, not here.
 */
final class AccessSessionPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $user): bool
    {
        return $this->tenant->organization() !== null && $user->can('membership.view');
    }
}
