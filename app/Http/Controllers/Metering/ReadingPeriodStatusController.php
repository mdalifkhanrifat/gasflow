<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ManageReadingPeriods;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\MoveReadingPeriodRequest;
use App\Http\Resources\Metering\ReadingPeriodResource;
use App\Models\Buildings\Building;

class ReadingPeriodStatusController extends Controller
{
    /**
     * Moves a period on, back to collecting, or cancels it
     * (reading_period.manage, and the permission of that move).
     */
    public function update(MoveReadingPeriodRequest $request, string $building, int $period, ManageReadingPeriods $periods): ReadingPeriodResource
    {
        $record = Building::allowing('manageReadingPeriods', $building);
        $reason = $request->validated('reason');

        return new ReadingPeriodResource($periods->moveTo(
            $record,
            $record->readingPeriods()->live()->findOrFail($period),
            $request->string('status')->toString(),
            is_string($reason) ? $reason : null,
        ));
    }
}
