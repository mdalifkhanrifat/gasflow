<?php

namespace App\Http\Controllers\Buildings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\BuildingTableRequest;
use App\Http\Resources\Buildings\BuildingProfileResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
     * One of those buildings; any other is not found.
     */
    public function show(string $building, TenantContext $tenant): BuildingProfileResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return new BuildingProfileResource(
            Building::query()->readableIn($organization->id)->where('public_id', $building)->firstOrFail(),
        );
    }
}
