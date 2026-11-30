<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\InviteMember;
use App\Actions\Tenancy\ManageMembership;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\ChangeMembershipRequest;
use App\Http\Requests\Tenancy\InviteMemberRequest;
use App\Http\Requests\Tenancy\MembershipTableRequest;
use App\Http\Resources\Tenancy\MembershipResource;
use App\Models\Tenancy\OrganizationMembership;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MembershipController extends Controller
{
    /**
     * The members of the request's organization with their users and roles.
     */
    public function index(MembershipTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return MembershipResource::collection($request->paginate(
            OrganizationMembership::query()
                ->select('organization_memberships.*')
                ->join('users', 'users.id', '=', 'organization_memberships.user_id')
                ->where('organization_memberships.organization_id', $organization->id)
                ->with(['user', 'roles']),
        ));
    }

    /**
     * Invites a person into the request's organization by email.
     */
    public function store(InviteMemberRequest $request, TenantContext $tenant, InviteMember $invite): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        $membership = $invite->handle(
            $organization,
            $request->string('email')->toString(),
            $request->filled('name') ? $request->string('name')->toString() : null,
            array_values($request->array('roles')),
        );

        return (new MembershipResource($membership->load(['user', 'roles'])))->response()->setStatusCode(201);
    }

    /**
     * Suspends, restores or revokes a member (not one's own membership).
     */
    public function update(ChangeMembershipRequest $request, int $membership, TenantContext $tenant, ManageMembership $manage): MembershipResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $changed = $manage->changeStatus($organization, $membership, (int) $request->user()?->id, $request->string('status')->toString());

        return new MembershipResource($changed->load(['user', 'roles']));
    }
}
