<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\ManageBuildingAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\AccessGrantTableRequest;
use App\Http\Requests\Tenancy\GrantBuildingAccessRequest;
use App\Http\Requests\Tenancy\RevokeAccessGrantRequest;
use App\Http\Resources\Tenancy\AccessGrantResource;
use App\Models\Tenancy\BuildingAccessGrant;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AccessGrantController extends Controller
{
    /**
     * The grants the request's organization gave (its buildings) or received.
     */
    public function index(AccessGrantTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return AccessGrantResource::collection($request->paginate($this->listed($organization->id)));
    }

    /**
     * Gives another organization access to an own building.
     */
    public function store(GrantBuildingAccessRequest $request, TenantContext $tenant, ManageBuildingAccess $access): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        $grant = $access->grant(
            $organization,
            $request->string('building')->toString(),
            $request->string('grantee')->toString(),
            $request->string('access_role')->toString(),
            $request->string('valid_from')->toString(),
            $request->filled('valid_to') ? $request->string('valid_to')->toString() : null,
        );

        return (new AccessGrantResource($this->listed($organization->id)->whereKey($grant->id)->firstOrFail()))
            ->response()->setStatusCode(201);
    }

    /**
     * Revokes a grant of an own building.
     */
    public function update(RevokeAccessGrantRequest $request, int $grant, TenantContext $tenant, ManageBuildingAccess $access): AccessGrantResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $access->revoke($organization, $grant);

        return new AccessGrantResource($this->listed($organization->id)->whereKey($grant)->firstOrFail());
    }

    /**
     * Grants of the organization as owner or grantee, with the other side's
     * name and the building (when visible).
     *
     * @return Builder<BuildingAccessGrant>
     */
    private function listed(int $organizationId): Builder
    {
        return BuildingAccessGrant::query()
            ->select('building_access_grants.*', 'partner.public_id as partner_public_id', 'partner.name as partner_name')
            ->leftJoin('buildings', 'buildings.id', '=', 'building_access_grants.building_id')
            ->leftJoinLateral('select * from access_grant_partner(building_access_grants.id)', 'partner')
            ->where(fn (Builder $query) => $query
                ->where('building_access_grants.building_owner_organization_id', $organizationId)
                ->orWhere('building_access_grants.grantee_organization_id', $organizationId))
            ->with('building');
    }
}
