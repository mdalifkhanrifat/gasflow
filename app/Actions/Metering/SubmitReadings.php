<?php

namespace App\Actions\Metering;

use App\Models\Buildings\Building;
use App\Models\Metering\Meter;
use App\Models\Metering\MeterReading;
use App\Models\Metering\MeterReadingRevision;
use App\Models\Metering\ReadingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes the readings of a period while it is collecting: submits one, submits
 * a returned one again, and replaces a wrong approved one (V7.56). The caller
 * gives the reading and its time; the previous reading, consumption, placement
 * and handover are worked out here. The database checks the numbers too; only
 * this class checks the reading days, the occupant and that readings follow on
 * from each other. The period is always locked before the meter.
 *
 * @phpstan-type Measured array{meter_assignment_id: int, meter_occupancy_assignment_id: int|null, previous_reading: string, current_reading: string, meter_factor_snapshot: string, consumption: string, reading_taken_at: CarbonImmutable}
 */
final class SubmitReadings
{
    public function __construct(private readonly ManageMeters $meters) {}

    /**
     * The same key with the same details gives the reading it made before.
     *
     * @param  array{meter_id: int, reading: int|float|string, taken_at?: string|null, note?: string|null, idempotency_key: string}  $details  validated by SubmitReadingRequest
     *
     * @throws ValidationException when the period takes no readings, the meter has one, or the day or reading does not fit
     */
    public function submit(Building $building, ReadingPeriod $period, array $details): MeterReading
    {
        return DB::transaction(function () use ($building, $period, $details): MeterReading {
            $period = $this->lockPeriod($building, $period);
            $meter = $building->meters()->live()->lockForUpdate()->find($details['meter_id'])
                ?? throw ValidationException::withMessages(['meter_id' => __('metering.reading_meter_unknown')]);
            $takenAt = $this->time($building, $details['taken_at'] ?? null);
            $note = $details['note'] ?? null;

            $made = $this->madeWith($building, $details['idempotency_key']);
            if ($made !== null) {
                return $this->isSame($made, $period, $meter, $details['reading'], $takenAt) && $made->notes === $note ? $made : $this->refuseKey();
            }

            $this->requireCollecting($period);
            $this->refuseEnded($meter);
            if ($period->readings()->standing()->where('meter_id', $meter->id)->exists()) {
                throw ValidationException::withMessages(['meter_id' => __('metering.reading_exists')]);
            }

            return $this->create($period, $meter, $this->measure($building, $period, $meter, $details['reading'], $takenAt), $note, $details['idempotency_key']);
        });
    }

    /**
     * Submits a returned reading again, now in the name of who does so. What
     * is left out stays as it was.
     *
     * @param  array{reading: int|float|string, taken_at?: string|null, note?: string|null}  $details  validated by ResubmitReadingRequest
     *
     * @throws ValidationException when it was not returned, or the day or reading does not fit
     */
    public function resubmit(Building $building, ReadingPeriod $period, MeterReading $reading, array $details): MeterReading
    {
        return DB::transaction(function () use ($building, $period, $reading, $details): MeterReading {
            [$period, $meter, $reading] = $this->lock($building, $period, $reading);
            $this->requireCollecting($period);
            if ($reading->status !== 'correction_requested') {
                throw ValidationException::withMessages(['status' => __('metering.reading_not_returned')]);
            }

            $takenAt = $this->time($building, $details['taken_at'] ?? null) ?? $this->takenAt($reading);
            $reading->forceFill([
                ...$this->measure($building, $period, $meter, $details['reading'], $takenAt),
                'notes' => array_key_exists('note', $details) ? $details['note'] : $reading->notes,
                // Left empty: the database fills in the current user.
                'submitted_by' => null, 'submitted_at' => now(), 'status' => 'submitted',
            ])->save();

            return $reading->refresh();
        });
    }

    /**
     * Supersedes a wrong approved reading, with the reason, and submits the
     * right one, which is approved again. Without a time it is that of the
     * wrong one, and it keeps the photo until another is sent. The same key with the same details gives the reading it made
     * before.
     *
     * @param  array{reading: int|float|string, taken_at?: string|null, reason: string, idempotency_key: string}  $details  validated by CorrectReadingRequest
     *
     * @throws ValidationException when it is not approved, the meter left, or the day or reading does not fit
     */
    public function correct(Building $building, ReadingPeriod $period, MeterReading $wrong, array $details): MeterReading
    {
        return DB::transaction(function () use ($building, $period, $wrong, $details): MeterReading {
            [$period, $meter, $wrong] = $this->lock($building, $period, $wrong);
            $takenAt = $this->time($building, $details['taken_at'] ?? null) ?? $this->takenAt($wrong);

            $made = $this->madeWith($building, $details['idempotency_key']);
            if ($made !== null) {
                $same = $made->id !== $wrong->id && $this->isSame($made, $period, $meter, $details['reading'], $takenAt)
                    && $wrong->revisions()->where('reason', $details['reason'])->exists();

                return $same ? $made : $this->refuseKey();
            }

            $this->requireCollecting($period);
            $this->refuseEnded($meter);
            if ($wrong->status !== 'approved') {
                throw ValidationException::withMessages(['status' => __('metering.reading_not_approved')]);
            }

            $measured = $this->measureWithout($wrong, fn (): array => $this->measure($building, $period, $meter, $details['reading'], $takenAt));
            $this->supersede($wrong, $measured, $details['reason']);

            return $this->create($period, $meter, $measured, $wrong->notes, $details['idempotency_key'], $wrong->evidence_attachment_id);
        });
    }

    /**
     * What a reading of that time means: where the meter was, whom it is
     * billed to, and what it used since the last known reading.
     *
     * @return Measured
     *
     * @throws ValidationException when the day or the reading does not fit
     */
    private function measure(Building $building, ReadingPeriod $period, Meter $meter, int|float|string $reading, ?CarbonImmutable $takenAt): array
    {
        $takenAt ??= CarbonImmutable::now('UTC')->startOfSecond();
        $day = $takenAt->setTimezone($building->timezone)->toDateString();
        [$first, $last] = $period->readingDays();
        if ($day < $first || $day > $last || $day > now($building->timezone)->toDateString()) {
            throw ValidationException::withMessages(['taken_at' => __('metering.reading_day_outside', ['first' => $first, 'last' => $last])]);
        }

        $lastDay = $period->ends_on->toDateString();
        $expected = $meter->placementOn($lastDay)
            ?? throw ValidationException::withMessages(['meter_id' => __('metering.reading_meter_not_in_place', ['day' => $lastDay])]);
        $placement = $meter->placementOn($day);
        if ($placement?->id !== $expected->id) {
            throw ValidationException::withMessages(['taken_at' => __('metering.reading_meter_moved', ['day' => $lastDay])]);
        }
        $handover = $placement->handoverOn($day);
        if ($handover?->flat_occupancy_id !== $placement->handoverOn($lastDay)?->flat_occupancy_id) {
            throw ValidationException::withMessages(['taken_at' => __('metering.reading_occupant_changed', ['day' => $lastDay])]);
        }
        // A late reading of the period before may lie after the start of a short one.
        if ($meter->readings()->standing()->where('reading_period_id', '<>', $period->id)
            ->whereRaw('(reading_taken_at at time zone ?)::date >= ?', [$building->timezone, $day])->exists()) {
            throw ValidationException::withMessages(['taken_at' => __('metering.reading_later_exists')]);
        }

        $current = $this->number($reading);
        $previous = $meter->lastCountedReading($day);
        $known = $meter->lastKnownReading($day);
        if ($meter->rollover_max !== null && DB::scalar('select ?::numeric > ?::numeric', [$current, $meter->rollover_max])) {
            throw ValidationException::withMessages(['reading' => __('metering.reading_above_highest', ['reading' => (string) (float) $meter->rollover_max])]);
        }
        $consumption = $meter->consumption($previous, $current);
        if ($consumption === null || $meter->consumption($known, $current) === null) {
            throw ValidationException::withMessages(['reading' => __('metering.handover_reading_below', ['reading' => (string) (float) $known])]);
        }
        $next = $meter->nextKnownReading($day);
        if ($next !== null && $meter->consumption($current, $next) === null) {
            throw ValidationException::withMessages(['reading' => __('metering.reading_above_next', ['reading' => (string) (float) $next])]);
        }

        return [
            'meter_assignment_id' => $placement->id, 'meter_occupancy_assignment_id' => $handover?->id,
            'previous_reading' => $previous, 'current_reading' => $current,
            'meter_factor_snapshot' => $meter->meter_factor, 'consumption' => $consumption, 'reading_taken_at' => $takenAt,
        ];
    }

    /**
     * Measures as if the wrong reading had never counted. The revision that
     * supersedes it already holds the new numbers and is written once, so it
     * is superseded for the measuring only, and that is undone.
     *
     * @param  callable(): Measured  $measure
     * @return Measured
     */
    private function measureWithout(MeterReading $wrong, callable $measure): array
    {
        DB::beginTransaction();
        try {
            $this->supersede(MeterReading::query()->findOrFail($wrong->id), $wrong->only(['previous_reading', 'current_reading', 'consumption']), 'measuring');

            return $measure();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  array<string, mixed>  $numbers  those that take its place
     */
    private function supersede(MeterReading $wrong, array $numbers, string $reason): void
    {
        (new MeterReadingRevision)->forceFill([
            'meter_reading_id' => $wrong->id, 'revision_no' => 1, 'reason' => $reason,
            'previous_reading' => $numbers['previous_reading'], 'current_reading' => $numbers['current_reading'], 'consumption' => $numbers['consumption'],
        ])->save();
        $wrong->transitionTo('superseded', $reason);
    }

    /**
     * @param  Measured  $measured
     *
     * @throws ValidationException when another reading, out of sight here, has the key
     */
    private function create(ReadingPeriod $period, Meter $meter, array $measured, ?string $note, string $key, ?int $photoId = null): MeterReading
    {
        $reading = (new MeterReading)->forceFill([
            'building_id' => $period->building_id, 'reading_period_id' => $period->id, 'meter_id' => $meter->id,
            ...$measured, 'notes' => $note, 'idempotency_key' => $key, 'evidence_attachment_id' => $photoId,
        ]);
        try {
            DB::transaction(fn () => $reading->save());
        } catch (UniqueConstraintViolationException $exception) {
            throw str_contains($exception->getMessage(), 'idempotency_key') ? $this->keyUsed() : $exception;
        }

        return $reading;
    }

    /**
     * @return array{ReadingPeriod, Meter, MeterReading}
     */
    private function lock(Building $building, ReadingPeriod $period, MeterReading $reading): array
    {
        $period = $this->lockPeriod($building, $period);
        $meter = $this->meters->lock($reading->meter()->firstOrFail());

        return [$period, $meter, $period->readings()->live()->lockForUpdate()->findOrFail($reading->id)];
    }

    /**
     * Shared, so many can submit at once while the period cannot move.
     */
    private function lockPeriod(Building $building, ReadingPeriod $period): ReadingPeriod
    {
        return $building->readingPeriods()->live()->sharedLock()->findOrFail($period->id);
    }

    private function requireCollecting(ReadingPeriod $period): void
    {
        if ($period->status !== 'collecting') {
            throw ValidationException::withMessages(['period' => __('metering.reading_period_not_collecting')]);
        }
    }

    private function refuseEnded(Meter $meter): void
    {
        if ($meter->hasEnded()) {
            throw ValidationException::withMessages(['meter_id' => __('metering.meter_ended')]);
        }
    }

    private function madeWith(Building $building, string $key): ?MeterReading
    {
        return MeterReading::query()->live()->where('building_id', $building->id)->where('idempotency_key', $key)->first();
    }

    private function isSame(MeterReading $made, ReadingPeriod $period, Meter $meter, int|float|string $reading, ?CarbonImmutable $takenAt): bool
    {
        return $made->reading_period_id === $period->id && $made->meter_id === $meter->id
            && $made->current_reading === $this->number($reading)
            && ($takenAt === null || $takenAt->equalTo($made->reading_taken_at));
    }

    private function refuseKey(): never
    {
        throw $this->keyUsed();
    }

    private function keyUsed(): ValidationException
    {
        return ValidationException::withMessages(['idempotency_key' => __('metering.reading_key_used')]);
    }

    /**
     * A time without an offset is the building's.
     */
    private function time(Building $building, ?string $given): ?CarbonImmutable
    {
        return $given === null ? null : CarbonImmutable::parse($given, $building->timezone)->utc()->startOfSecond();
    }

    private function takenAt(MeterReading $reading): CarbonImmutable
    {
        return CarbonImmutable::instance($reading->reading_taken_at)->utc();
    }

    /**
     * The reading as the database writes it, with six decimals.
     */
    private function number(int|float|string $reading): string
    {
        return (string) DB::scalar('select round(?::numeric, 6)', [is_float($reading) ? number_format($reading, 6, '.', '') : (string) $reading]);
    }
}
