<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\InviteMember;
use App\Http\Controllers\Controller;
use App\Models\Tenancy\OrganizationMembership;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class MembershipInvitationController extends Controller
{
    /**
     * Sends a new invitation link for a membership that is still invited.
     */
    public function store(int $membership, TenantContext $tenant, InviteMember $invite): Response
    {
        Gate::authorize('create', OrganizationMembership::class);
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        $invite->resend($membership, $organization);

        return response()->noContent();
    }
}
