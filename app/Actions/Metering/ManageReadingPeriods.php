<?php

namespace App\Actions\Metering;

use App\Actions\Notifications\AnnounceReadings;
use App\Models\Buildings\Building;
use App\Models\Metering\ReadingPeriod;
use App\Services\Lifecycle\StatusRegistry;
use App\Services\Notifications\LocalText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Opens the reading periods of a building one after another, without a gap,
 * and moves them on (reading_period.manage; V7.56). The next opens once the
 * one before is approved, so no reading before it changes any more, and only
 * a period with none after it can still be cancelled. The database holds the
 * no-overlap, transition and undecided-reading rules too; the first day, the
 * length, the day of review and the reason for missing meters only this class.
 */
final class ManageReadingPeriods
{
    private const string ENTITY = 'reading_periods';

    public function __construct(private readonly StatusRegistry $statuses, private readonly AnnounceReadings $announce) {}

    /**
     * @param  array{starts_on?: string|null, ends_on?: string|null}  $details  validated by OpenReadingPeriodRequest
     *
     * @throws ValidationException when the one before is not approved, or the days do not fit
     */
    public function open(Building $building, array $details): ReadingPeriod
    {
        return DB::transaction(function () use ($building, $details): ReadingPeriod {
            // One opening at a time per building: the first has no row to lock.
            DB::select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', [self::ENTITY, (string) $building->id]);

            $startsOn = $this->firstDay($building, $details['starts_on'] ?? null);
            $latest = $startsOn->addMonthNoOverflow()->subDay();
            $endsOn = isset($details['ends_on']) ? CarbonImmutable::parse($details['ends_on']) : $startsOn->endOfMonth()->startOfDay()->min($latest);
            if ($endsOn->lt($startsOn)) {
                throw ValidationException::withMessages(['ends_on' => __('metering.period_dates_order')]);
            }
            if ($endsOn->gt($latest)) {
                throw ValidationException::withMessages(['ends_on' => __('metering.period_too_long', ['day' => $latest->toDateString()])]);
            }

            $period = new ReadingPeriod;
            $period->forceFill([
                'building_id' => $building->id,
                'period_year' => $endsOn->year, 'period_month' => $endsOn->month,
                'starts_on' => $startsOn->toDateString(), 'ends_on' => $endsOn->toDateString(),
            ])->save();

            return $period->refresh();
        });
    }

    /**
     * @throws ValidationException when the period may not move there, or the reason is missing
     */
    public function moveTo(Building $building, ReadingPeriod $period, string $status, ?string $reason): ReadingPeriod
    {
        return DB::transaction(function () use ($building, $period, $status, $reason): ReadingPeriod {
            // Held against new readings, which share-lock their period.
            $locked = $building->readingPeriods()->live()->lockForUpdate()->findOrFail($period->id);
            if (! $this->statuses->canTransition(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['status' => __('metering.period_move_refused')]);
            }
            $permission = $this->statuses->permissionFor(self::ENTITY, $locked->status, $status);
            if ($permission !== null) {
                Gate::authorize($permission, $building);
            }

            match ($status) {
                'review' => $this->requireLastDay($building, $locked),
                'approved' => $this->requireSettledReadings($locked, $reason),
                'cancelled' => $this->requireNoReadings($locked),
                default => null,
            };
            if ($reason === null && $this->statuses->requiresReason(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['reason' => __('metering.period_reason_needed')]);
            }

            $locked->transitionTo($status, $reason);
            if ($status === 'collecting') {
                $this->announce->started($building, $locked);
            }

            return $locked;
        });
    }

    /**
     * The day after the period before; the first period names its own.
     */
    private function firstDay(Building $building, ?string $given): CarbonImmutable
    {
        $previous = $building->readingPeriods()->live()->where('status', '<>', 'cancelled')->orderByDesc('ends_on')->first();
        if ($previous === null) {
            return CarbonImmutable::parse($given ?? throw ValidationException::withMessages(['starts_on' => __('metering.period_first_day_needed')]));
        }
        if (! in_array($previous->status, ReadingPeriod::SETTLED, true)) {
            throw ValidationException::withMessages(['period' => __('metering.period_previous_open')]);
        }

        $day = CarbonImmutable::parse($previous->ends_on)->addDay();
        if ($given !== null && $given !== $day->toDateString()) {
            throw ValidationException::withMessages(['starts_on' => __('metering.period_first_day_fixed', ['day' => $day->toDateString()])]);
        }
        if ($day->toDateString() > $this->today($building)) {
            throw ValidationException::withMessages(['starts_on' => __('metering.period_first_day_future', ['day' => $day->toDateString()])]);
        }

        return $day;
    }

    private function requireLastDay(Building $building, ReadingPeriod $period): void
    {
        if ($period->ends_on->toDateString() > $this->today($building)) {
            throw ValidationException::withMessages(['status' => __('metering.period_not_over', ['day' => $period->ends_on->toDateString()])]);
        }
    }

    private function requireSettledReadings(ReadingPeriod $period, ?string $reason): void
    {
        $progress = $period->progress();
        if ($progress['undecided'] > 0) {
            throw ValidationException::withMessages(['status' => self::count('metering.period_undecided', $progress['undecided'])]);
        }
        if ($progress['missing'] > 0 && $reason === null) {
            throw ValidationException::withMessages(['reason' => self::count('metering.period_missing_reason', $progress['missing'])]);
        }
    }

    private function requireNoReadings(ReadingPeriod $period): void
    {
        if ($period->hasStandingReadings()) {
            throw ValidationException::withMessages(['status' => __('metering.period_has_readings')]);
        }
    }

    private function today(Building $building): string
    {
        return now($building->timezone)->toDateString();
    }

    private static function count(string $message, int $number): string
    {
        return trans_choice($message, $number, ['count' => LocalText::number($number, App::currentLocale())]);
    }
}
