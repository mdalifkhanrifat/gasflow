<?php

namespace App\Http\Controllers\Metering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\ReadingPeriodMeterTableRequest;
use App\Http\Resources\Metering\ReadingPeriodMeterResource;
use App\Models\Buildings\Building;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The meters to read in a period: those in place on its last day, each with
 * its reading. It names no occupant, as a caretaker reads it too.
 */
class ReadingPeriodMeterController extends Controller
{
    public function index(ReadingPeriodMeterTableRequest $request, string $building, int $period): AnonymousResourceCollection
    {
        $found = Building::allowing('viewReadings', $building)->readingPeriods()->live()->findOrFail($period);

        return ReadingPeriodMeterResource::collection($request->paginate($found->placements()->withLastReading($found)));
    }
}
