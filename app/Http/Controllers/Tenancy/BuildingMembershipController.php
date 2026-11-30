<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\ManageBuildingMembership;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\AssignBuildingMembershipRequest;
use App\Http\Requests\Tenancy\BuildingMembershipTableRequest;
use App\Http\Requests\Tenancy\ChangeBuildingRolesRequest;
use App\Http\Resources\Tenancy\BuildingMembershipResource;
use App\Models\Tenancy\BuildingMembership;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BuildingMembershipController extends Controller
{
    /**
     * Where the organization's own people work: in the chosen building, or
     * in every building of the organization without one.
     */
    public function index(BuildingMembershipTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $building = $tenant->building();

        return BuildingMembershipResource::collection($request->paginate(
            BuildingMembership::query()
                ->select('building_memberships.*')
                ->join('organization_memberships', 'organization_memberships.id', '=', 'building_memberships.organization_membership_id')
                ->join('users', 'users.id', '=', 'organization_memberships.user_id')
                ->join('buildings', 'buildings.id', '=', 'building_memberships.building_id')
                ->where('organization_memberships.organization_id', $organization->id)
                ->when($building !== null, fn ($query) => $query->where('building_memberships.building_id', $building?->id))
                ->with(['building', 'membership.user', 'roles']),
        ));
    }

    /**
     * Places a member in a building with building roles (again, if ended).
     */
    public function store(AssignBuildingMembershipRequest $request, TenantContext $tenant, ManageBuildingMembership $manage): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        $placement = $manage->assign(
            $organization,
            $request->string('building')->toString(),
            $request->integer('membership'),
            array_values($request->array('roles')),
        );

        return (new BuildingMembershipResource($placement->load(['building', 'membership.user', 'roles'])))->response()->setStatusCode(201);
    }

    /**
     * Changes the building roles of a placement.
     */
    public function update(ChangeBuildingRolesRequest $request, int $buildingMembership, TenantContext $tenant, ManageBuildingMembership $manage): BuildingMembershipResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $placement = $manage->changeRoles($organization, $buildingMembership, array_values($request->array('roles')));

        return new BuildingMembershipResource($placement->load(['building', 'membership.user', 'roles']));
    }

    /**
     * Ends a placement: revoked, until now. The row stays as history.
     */
    public function destroy(int $buildingMembership, TenantContext $tenant, ManageBuildingMembership $manage): BuildingMembershipResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $placement = $manage->end($organization, $buildingMembership);

        return new BuildingMembershipResource($placement->load(['building', 'membership.user', 'roles']));
    }
}
