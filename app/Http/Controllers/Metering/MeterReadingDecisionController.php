<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ReviewReadings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\DecideReadingRequest;
use App\Http\Resources\Metering\MeterReadingResource;
use App\Models\User;

class MeterReadingDecisionController extends Controller
{
    /**
     * Approves a submitted reading, rejects it or sends it back.
     */
    public function update(DecideReadingRequest $request, ReviewReadings $readings): MeterReadingResource
    {
        /** @var array{decision: 'approved'|'rejected'|'correction_requested', reason?: string|null} $details */
        $details = $request->validated();
        /** @var User $reviewer */
        $reviewer = $request->user();

        return new MeterReadingResource($readings->decide(
            $request->building(), $request->period(), $request->reading(), $reviewer, $details['decision'], $details['reason'] ?? null,
        )->loadDetail());
    }
}
