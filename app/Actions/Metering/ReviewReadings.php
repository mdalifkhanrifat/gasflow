<?php

namespace App\Actions\Metering;

use App\Actions\Notifications\AnnounceReadings;
use App\Models\Buildings\Building;
use App\Models\Metering\Meter;
use App\Models\Metering\MeterReading;
use App\Models\Metering\ReadingApproval;
use App\Models\Metering\ReadingPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Decides on submitted readings while their period is collecting or in
 * review (meter_reading.approve; V7.56). Nobody approves their own reading,
 * except who may also correct an approved one: an organization admin (owner,
 * 2026-12-26). The database keeps the decision and its reason for good; the
 * rule on one's own reading is checked only here.
 */
final class ReviewReadings
{
    /** Statuses of a period in which its readings are decided. */
    private const array DECIDING = ['collecting', 'review'];

    public function __construct(private readonly ManageMeters $meters, private readonly AnnounceReadings $announce) {}

    /**
     * @param  'approved'|'rejected'|'correction_requested'  $decision
     *
     * @throws ValidationException when it waits for no decision, is the reviewer's own, or no longer fits what is known of the meter
     */
    public function decide(Building $building, ReadingPeriod $period, MeterReading $reading, User $reviewer, string $decision, ?string $reason): MeterReading
    {
        return DB::transaction(function () use ($building, $period, $reading, $reviewer, $decision, $reason): MeterReading {
            // Locked as in SubmitReadings: the period, the meter, the reading.
            $period = $building->readingPeriods()->live()->sharedLock()->findOrFail($period->id);
            $meter = $this->meters->lock($reading->meter()->firstOrFail());
            $reading = $period->readings()->live()->lockForUpdate()->findOrFail($reading->id);

            $refusal = match (true) {
                ! in_array($period->status, self::DECIDING, true) => 'metering.reading_period_not_deciding',
                $reading->status !== 'submitted' => 'metering.reading_not_waiting',
                $decision !== 'approved' => null,
                $reading->submitted_by === $reviewer->id && Gate::forUser($reviewer)->denies('reviseReadings', $building) => 'metering.reading_own',
                ! $this->stillFits($building, $meter, $reading) => 'metering.reading_outdated',
                default => null,
            };
            if ($refusal !== null) {
                throw ValidationException::withMessages(['decision' => __($refusal)]);
            }

            $approval = (new ReadingApproval)->forceFill(['meter_reading_id' => $reading->id, 'decision' => $decision, 'reason' => $reason]);
            $approval->save();
            $reading->transitionTo($decision, $reason);
            if ($decision === 'correction_requested') {
                $this->announce->returned($building, $reading, $approval);
            }

            return $reading;
        });
    }

    /**
     * Whether the meter still has the placement, occupant and previous
     * reading the submitted one was worked out from. A handover written since
     * can change them.
     */
    private function stillFits(Building $building, Meter $meter, MeterReading $reading): bool
    {
        $day = CarbonImmutable::instance($reading->reading_taken_at)->setTimezone($building->timezone)->toDateString();
        $placement = $meter->placementOn($day);

        return $placement?->id === $reading->meter_assignment_id
            && $placement?->handoverOn($day)?->id === $reading->meter_occupancy_assignment_id
            && $meter->lastCountedReading($day) === $reading->previous_reading;
    }
}
