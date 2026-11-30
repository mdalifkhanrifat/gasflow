<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\ChooseBuilding;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\ChooseBuildingRequest;
use App\Http\Resources\Buildings\BuildingResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class BuildingContextController extends Controller
{
    /**
     * The buildings the user may work in within the request's organization
     * (the topbar's choice): those the organization may access where the
     * user holds a permission (BuildingPolicy).
     */
    public function index(Request $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization();
        $user = $request->user();

        $buildings = $organization === null || $user === null ? collect() : Building::query()
            ->active()
            ->accessibleBy($organization->id)
            ->orderBy('name')
            ->get()
            ->filter(fn (Building $building): bool => $user->can('view', $building))
            ->values();

        return BuildingResource::collection($buildings);
    }

    /**
     * Work in one building of the current organization (or all of them) from the next request on.
     */
    public function update(ChooseBuildingRequest $request, TenantContext $tenant, ChooseBuilding $choose): Response
    {
        $building = $request->input('building');

        $choose->handle($tenant->organization(), is_string($building) ? $building : null, $request->session());

        return response()->noContent();
    }
}
