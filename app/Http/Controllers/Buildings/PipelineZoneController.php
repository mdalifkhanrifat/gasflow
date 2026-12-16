<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManagePipelineZones;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\SavePipelineZoneRequest;
use App\Http\Resources\Buildings\PipelineZoneResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The pipeline zones of one building, by code, and whether the user writes
 * them (meta.manages: setup.manage there and module.system_setup in its
 * plan). A building, or a zone in it, that the user may not read (or, for a
 * write, not manage) is not found.
 */
class PipelineZoneController extends Controller
{
    public function index(string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewSetup', $building);

        return PipelineZoneResource::collection($record->pipelineZones()->live()->orderBy('code')->get())
            ->additional(['meta' => ['manages' => Gate::allows('manageSetup', $record)]]);
    }

    public function store(SavePipelineZoneRequest $request, ManagePipelineZones $zones): JsonResponse
    {
        return (new PipelineZoneResource($zones->create($request->building(), $request->validated())))->response()->setStatusCode(201);
    }

    public function update(SavePipelineZoneRequest $request, ManagePipelineZones $zones): PipelineZoneResource
    {
        return new PipelineZoneResource($zones->update($request->zone(), $request->validated()));
    }

    /**
     * Hides the zone, into the recycle bin.
     */
    public function destroy(string $building, int $zone, ManagePipelineZones $zones): Response
    {
        $zones->delete(Building::allowing('manageSetup', $building)->pipelineZones()->live()->findOrFail($zone));

        return response()->noContent();
    }
}
