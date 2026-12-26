<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ManageMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\MeterTableRequest;
use App\Http\Requests\Metering\SaveMeterRequest;
use App\Http\Resources\Metering\MeterResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The meters of one building, and whether the user writes them
 * (meta.manages). A building, or a meter in it, that the user may not read
 * (or, for a write, not manage) is not found.
 */
class MeterController extends Controller
{
    public function index(MeterTableRequest $request, string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewMeters', $building);

        return MeterResource::collection($request->paginate($record->meters()->getQuery()->live()->withPlacement()))
            ->additional(['meta' => ['manages' => Gate::allows('manageMeters', $record)]]);
    }

    public function store(SaveMeterRequest $request, ManageMeters $meters): JsonResponse
    {
        return (new MeterResource($meters->create($request->building(), $request->validated())))->response()->setStatusCode(201);
    }

    public function update(SaveMeterRequest $request, string $building, int $meter, ManageMeters $meters): MeterResource
    {
        return new MeterResource($meters->update($request->building()->meters()->live()->findOrFail($meter), $request->validated()));
    }

    /**
     * Hides a meter entered by mistake, into the recycle bin.
     */
    public function destroy(string $building, int $meter, ManageMeters $meters): Response
    {
        $meters->delete(Building::allowing('manageMeters', $building)->meters()->live()->findOrFail($meter));

        return response()->noContent();
    }
}
