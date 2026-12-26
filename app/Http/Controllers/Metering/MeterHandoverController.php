<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\HandOverMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\HandOverMeterRequest;
use App\Http\Resources\Metering\MeterHandoverResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Whom a meter was billed to over time, newest first, cancelled ones too
 * (meta.manages: whether the user writes them). It names occupants, so it
 * needs occupancy.view beside meter.view.
 */
class MeterHandoverController extends Controller
{
    public function index(string $building, int $meter): AnonymousResourceCollection
    {
        $record = Building::allowing('viewMeters', $building);
        abort_unless(Gate::allows('viewOccupancy', $record), 404);
        $handovers = $record->meters()->live()->findOrFail($meter)->handovers()->live()->withOccupant()
            ->orderByDesc('meter_occupancy_assignments.valid_from')->orderByDesc('meter_occupancy_assignments.id')->get();

        return MeterHandoverResource::collection($handovers)
            ->additional(['meta' => ['manages' => Gate::allows('manageMeters', $record)]]);
    }

    public function store(HandOverMeterRequest $request, HandOverMeters $handovers): JsonResponse
    {
        /** @var array{occupancy_id: int, handed_over_on: string, reading: int|float|string, closing_reading?: int|float|string|null, note?: string|null} $details */
        $details = $request->validated();

        return (new MeterHandoverResource($handovers->handOver($request->meter(), $details)))->response()->setStatusCode(201);
    }
}
