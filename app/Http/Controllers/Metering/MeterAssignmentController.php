<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\PlaceMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\PlaceMeterRequest;
use App\Http\Resources\Metering\MeterAssignmentResource;
use Illuminate\Http\JsonResponse;

class MeterAssignmentController extends Controller
{
    /**
     * Places a meter in a flat, or in the building itself.
     */
    public function store(PlaceMeterRequest $request, PlaceMeters $places): JsonResponse
    {
        /** @var array{flat_id?: int|null, valid_from: string, opening_reading: int|float|string} $details */
        $details = $request->validated();

        return (new MeterAssignmentResource($places->place($request->building(), $request->meter(), $details)))->response()->setStatusCode(201);
    }
}
