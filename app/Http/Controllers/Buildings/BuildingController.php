<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageBuildings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\BuildingTableRequest;
use App\Http\Requests\Buildings\SaveBuildingRequest;
use App\Http\Resources\Buildings\BuildingProfileResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class BuildingController extends Controller
{
    /**
     * The buildings the context organization owns or is granted, in any
     * status, where the user holds building.view. Scoped by the application,
     * not only by row-level security.
     */
    public function index(BuildingTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return BuildingProfileResource::collection($request->paginate(Building::query()->readableIn($organization->id)));
    }

    /**
     * One of those buildings, and whether the user writes its flats
     * (meta.manages_flats); any other is not found.
     */
    public function show(string $building, TenantContext $tenant): BuildingProfileResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        $record = Building::query()->readableIn($organization->id)->where('public_id', $building)->firstOrFail();

        return (new BuildingProfileResource($record))->additional(['meta' => ['manages_flats' => Gate::allows('manageFlats', $record)]]);
    }

    /**
     * A new building of the context organization (building.create).
     */
    public function store(SaveBuildingRequest $request, TenantContext $tenant, ManageBuildings $buildings): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return (new BuildingProfileResource($buildings->create($organization, $request->validated())))->response()->setStatusCode(201);
    }

    /**
     * The details of a building the organization owns (building.update).
     */
    public function update(SaveBuildingRequest $request, string $building, ManageBuildings $buildings): BuildingProfileResource
    {
        return new BuildingProfileResource($buildings->update(Building::changeable($building), $request->validated()));
    }

    /**
     * Hides a building the organization owns, into the recycle bin (building.update).
     */
    public function destroy(string $building, ManageBuildings $buildings): Response
    {
        $buildings->delete(Building::changeable($building));

        return response()->noContent();
    }
}
