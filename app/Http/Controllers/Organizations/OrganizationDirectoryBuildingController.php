<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\OrganizationDirectoryBuildingTableRequest;
use App\Http\Resources\Organizations\OrganizationDirectoryBuildingResource;
use App\Models\Organizations\OrganizationDirectoryBuilding;
use App\Models\Organizations\OrganizationDirectoryEntry;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrganizationDirectoryBuildingController extends Controller
{
    /**
     * The buildings one organization owns, with their running subscription
     * and plan (D73-4), for platform.organization_directory; an organization
     * outside the directory (unknown or deleted) is not found.
     */
    public function index(OrganizationDirectoryBuildingTableRequest $request, string $organization): AnonymousResourceCollection
    {
        abort_unless(OrganizationDirectoryEntry::listing()->whereKey($organization)->exists(), 404);

        return OrganizationDirectoryBuildingResource::collection($request->paginate(OrganizationDirectoryBuilding::of($organization)));
    }
}
