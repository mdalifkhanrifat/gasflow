<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\OrganizationDirectoryTableRequest;
use App\Http\Resources\Organizations\OrganizationDirectoryEntryResource;
use App\Models\Organizations\OrganizationDirectoryEntry;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrganizationDirectoryController extends Controller
{
    /**
     * Every organization on the platform (D73-4), with the figures of the
     * whole directory beside the page, for platform.organization_directory.
     * Read through the narrow lookup: no tenant row is opened.
     */
    public function index(OrganizationDirectoryTableRequest $request): AnonymousResourceCollection
    {
        return OrganizationDirectoryEntryResource::collection($request->paginate(OrganizationDirectoryEntry::listing()))
            ->additional(['summary' => OrganizationDirectoryEntry::summary()]);
    }
}
