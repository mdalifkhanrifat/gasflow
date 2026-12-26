<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\HandOverMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\CancelMeterHandoverRequest;
use App\Http\Resources\Metering\MeterHandoverResource;

class MeterHandoverCancellationController extends Controller
{
    /**
     * Cancels a handover entered by mistake; it stays in the history.
     */
    public function update(CancelMeterHandoverRequest $request, HandOverMeters $handovers): MeterHandoverResource
    {
        return new MeterHandoverResource($handovers->cancel($request->meter(), $request->handover(), $request->string('reason')->toString()));
    }
}
