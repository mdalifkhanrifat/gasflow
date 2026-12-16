<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageVendorAssignments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\AssignVendorRequest;
use App\Http\Resources\Buildings\VendorAssignmentResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The gas vendors of one building over time, newest first, and whether the
 * user writes them (meta.manages). A building the user may not read (or,
 * for a write, not manage) is not found.
 */
class VendorAssignmentController extends Controller
{
    public function index(string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewOwnership', $building);

        return VendorAssignmentResource::collection($record->vendorAssignments()->getQuery()->live()->withVendor()
            ->orderByDesc('valid_from')->orderByDesc('building_vendor_assignments.id')->get())
            ->additional(['meta' => ['manages' => Gate::allows('manageOwnership', $record)]]);
    }

    public function store(AssignVendorRequest $request, ManageVendorAssignments $assignments): JsonResponse
    {
        /** @var array{vendor: string, agreement_reference?: string|null, valid_from: string} $details */
        $details = $request->validated();

        return (new VendorAssignmentResource($assignments->assign($request->building(), $details)))->response()->setStatusCode(201);
    }
}
