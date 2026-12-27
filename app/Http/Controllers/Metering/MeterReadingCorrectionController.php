<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\SubmitReadings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\CorrectReadingRequest;
use App\Http\Resources\Metering\MeterReadingResource;

class MeterReadingCorrectionController extends Controller
{
    /**
     * Replaces a wrong approved reading; the answer is the new one, which
     * waits for approval (201, or 200 when its key was sent before).
     */
    public function store(CorrectReadingRequest $request, SubmitReadings $readings): MeterReadingResource
    {
        /** @var array{reading: int|float|string, taken_at?: string|null, reason: string, idempotency_key: string} $details */
        $details = $request->validated();

        return new MeterReadingResource($readings->correct($request->building(), $request->period(), $request->reading(), $details)->loadDetail());
    }
}
