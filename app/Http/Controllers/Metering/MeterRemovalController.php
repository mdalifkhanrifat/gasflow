<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\PlaceMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\RemoveMeterRequest;
use App\Http\Resources\Metering\MeterResource;

class MeterRemovalController extends Controller
{
    /**
     * Removes a meter for good, ending its place.
     */
    public function update(RemoveMeterRequest $request, PlaceMeters $places): MeterResource
    {
        /** @var array{removed_on: string, closing_reading?: int|float|string|null, reason?: string|null} $details */
        $details = $request->validated();

        return new MeterResource($places->remove($request->building(), $request->meter(), $details));
    }
}
