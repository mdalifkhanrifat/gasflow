<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\InviteMember;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\InviteMemberRequest;
use App\Http\Resources\Tenancy\MembershipResource;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class MembershipController extends Controller
{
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

        return (new MembershipResource($membership->load('user')))->response()->setStatusCode(201);
    }
}
