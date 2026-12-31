<?php

namespace App\Models\Metering;

use App\Models\Buildings\Flat;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Where a meter sat for a time (V7.54): in a flat, or without one a meter of
 * the building itself. Meter, flat, first day and opening reading never
 * change; the last day and closing reading are written once. A meter has one
 * place and a flat one meter at a time. Reached only through its meter.
 *
 * @property int $id
 * @property int $building_id
 * @property int $meter_id
 * @property int|null $flat_id
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to the last day; null: still there
 * @property string|null $opening_reading
 * @property string|null $closing_reading
 * @property string|null $note
 * @property string $meter_number with withReadingOf(), as all below
 * @property string $meter_type
 * @property string $meter_status
 * @property string|null $flat_code null for a meter of the building itself
 * @property string $reading_state missing / undecided / approved
 * @property int|null $reading_id
 * @property string|null $reading_status
 * @property string|null $previous_reading
 * @property string|null $current_reading
 * @property string|null $consumption
 * @property string|null $reading_taken_at
 * @property bool $reading_has_photo
 * @property string $last_reading with withLastReading(), as the next one
 * @property string|null $rollover_max
 */
class MeterAssignment extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date', 'opening_reading' => 'decimal:6', 'closing_reading' => 'decimal:6'];
    }

    /** @return BelongsTo<Meter, $this> */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }

    /**
     * Whom it was billed to there over time.
     *
     * @return HasMany<MeterHandover, $this>
     */
    public function handovers(): HasMany
    {
        return $this->hasMany(MeterHandover::class);
    }

    /**
     * The handover it is billed by on that day, if any.
     */
    public function handoverOn(string $day): ?MeterHandover
    {
        return $this->handovers()->standing()->where('valid_from', '<=', $day)
            ->where(fn ($days) => $days->whereNull('valid_to')->orWhere('valid_to', '>=', $day))->first();
    }

    /**
     * Its flat, a deleted one too: history keeps the code.
     *
     * @return BelongsTo<Flat, $this>
     */
    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class)->withTrashed();
    }

    /**
     * The placements on the last day of the period, with their meter, flat
     * code and the meter's reading of the period that still counts. All are
     * columns of the row, so a list may search, filter and sort by them.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withReadingOf(Builder $query, ReadingPeriod $period): void
    {
        $lastDay = $period->ends_on->toDateString();
        $reading = DB::table('meter_readings')
            ->whereColumn('meter_readings.meter_id', 'placed.meter_id')
            ->where('meter_readings.reading_period_id', $period->id)
            ->where('meter_readings.is_deleted', false)
            ->whereNotIn('meter_readings.status', ['rejected', 'superseded'])
            ->orderByDesc('meter_readings.id')
            ->limit(1);

        $query->fromSub(
            DB::table('meter_assignments as placed')
                ->join('meters', 'meters.id', '=', 'placed.meter_id')
                ->leftJoin('flats', 'flats.id', '=', 'placed.flat_id')
                ->leftJoinLateral($reading, 'reading')
                ->where('placed.building_id', $period->building_id)
                ->where('placed.is_deleted', false)
                ->where('meters.is_deleted', false)
                ->where('placed.valid_from', '<=', $lastDay)
                ->where(fn ($days) => $days->whereNull('placed.valid_to')->orWhere('placed.valid_to', '>=', $lastDay))
                ->select('placed.*', 'meters.meter_number', 'meters.meter_type', 'meters.status as meter_status', 'flats.code as flat_code',
                    'reading.id as reading_id', 'reading.status as reading_status', 'reading.previous_reading', 'reading.current_reading',
                    'reading.consumption', 'reading.reading_taken_at')
                ->selectRaw('reading.evidence_attachment_id is not null as reading_has_photo')
                ->selectRaw("case when reading.id is null then 'missing' when reading.status = 'approved' then 'approved' else 'undecided' end as reading_state"),
            'meter_assignments',
        );
    }

    /**
     * After withReadingOf(): the reading that one of the period follows, as
     * SubmitReadings works it out today (Meter::lastKnownReading()), and the
     * highest the meter shows before it starts again at 0.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withLastReading(Builder $query, ReadingPeriod $period): void
    {
        $today = now($period->building()->firstOrFail()->timezone)->toDateString();

        $query->select('meter_assignments.*')
            ->selectRaw(<<<'SQL'
                round(coalesce(
                    meter_assignments.previous_reading,
                    (select point.reading from meter_reading_points(meter_assignments.meter_id) as point
                      where point.point_on <= ?::date order by point.point_on desc limit 1),
                    (select meters.initial_reading from meters where meters.id = meter_assignments.meter_id)
                ), 6) as last_reading
                SQL, [min($today, $period->readingDays()[1])])
            ->selectRaw('(select meters.rollover_max from meters where meters.id = meter_assignments.meter_id) as rollover_max');
    }
}
