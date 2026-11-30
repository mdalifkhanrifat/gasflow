<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\ManageMembership;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\AssignMembershipRolesRequest;
use App\Http\Resources\Tenancy\MembershipResource;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

class MembershipRoleController extends Controller
{
    /**
     * The organization roles a member holds from now on.
     */
    public function update(AssignMembershipRolesRequest $request, int $membership, TenantContext $tenant, ManageMembership $manage): MembershipResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $changed = $manage->assignRoles($organization, $membership, (int) $request->user()?->id, array_values($request->array('roles')));

        return new MembershipResource($changed->load(['user', 'roles']));
    }
}
