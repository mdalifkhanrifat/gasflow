<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\PlaceMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\EndMeterAssignmentRequest;
use App\Http\Resources\Metering\MeterAssignmentResource;

class MeterAssignmentEndController extends Controller
{
    /**
     * Takes a meter out of its place; it can be placed again.
     */
    public function update(EndMeterAssignmentRequest $request, string $building, int $meter, int $assignment, PlaceMeters $places): MeterAssignmentResource
    {
        /** @var array{valid_to: string, closing_reading?: int|float|string|null, reason?: string|null} $details */
        $details = $request->validated();
        $placement = $request->meter()->assignments()->live()->findOrFail($assignment);

        return new MeterAssignmentResource($places->end($request->meter(), $placement, $details));
    }
}
