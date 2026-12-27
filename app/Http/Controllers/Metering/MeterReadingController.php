<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\SubmitReadings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\ResubmitReadingRequest;
use App\Http\Requests\Metering\SubmitReadingRequest;
use App\Http\Resources\Metering\MeterReadingResource;
use App\Models\Buildings\Building;

/**
 * The readings of a period, one at a time; ReadingPeriodMeterController lists
 * them by meter.
 */
class MeterReadingController extends Controller
{
    public function show(string $building, int $period, int $reading): MeterReadingResource
    {
        $found = Building::allowing('viewReadings', $building)->readingPeriods()->live()->findOrFail($period)
            ->readings()->live()->findOrFail($reading);

        return new MeterReadingResource($found->loadDetail());
    }

    /**
     * 201 for a new reading, 200 when its key was sent before.
     */
    public function store(SubmitReadingRequest $request, SubmitReadings $readings): MeterReadingResource
    {
        /** @var array{meter_id: int, reading: int|float|string, taken_at?: string|null, note?: string|null, idempotency_key: string} $details */
        $details = $request->validated();

        return new MeterReadingResource($readings->submit($request->building(), $request->period(), $details)->loadDetail());
    }

    /**
     * Submits a returned reading again.
     */
    public function update(ResubmitReadingRequest $request, SubmitReadings $readings): MeterReadingResource
    {
        /** @var array{reading: int|float|string, taken_at?: string|null, note?: string|null} $details */
        $details = $request->validated();

        return new MeterReadingResource($readings->resubmit($request->building(), $request->period(), $request->reading(), $details)->loadDetail());
    }
}
