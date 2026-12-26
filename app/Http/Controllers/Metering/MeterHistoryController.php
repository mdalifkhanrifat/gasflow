<?php

namespace App\Http\Controllers\Metering;

use App\Http\Controllers\Controller;
use App\Http\Resources\Metering\MeterAssignmentResource;
use App\Http\Resources\Metering\MeterEventResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;

class MeterHistoryController extends Controller
{
    /**
     * Where a meter sat and what happened to it, newest first (meter.view in its building).
     */
    public function show(string $building, int $meter): JsonResponse
    {
        $record = Building::allowing('viewMeters', $building)->meters()->live()->findOrFail($meter);

        return response()->json(['data' => [
            'placements' => MeterAssignmentResource::collection($record->assignments()->live()->with('flat')->orderByDesc('valid_from')->get()),
            'events' => MeterEventResource::collection($record->events()->live()->orderByDesc('event_at')->orderByDesc('id')->get()),
        ]]);
    }
}
