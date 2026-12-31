<?php

namespace App\Models\Metering;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use App\Models\Reconciliation\MeterReconciliation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The days for which the meters of a building are read once (V7.56), named
 * after the month of its last day. Periods of a building follow each other
 * without a gap. Reached only through its building: who reads and writes it
 * is BuildingPolicy::viewReadings() and manageReadingPeriods().
 *
 * @property int $id
 * @property int $building_id
 * @property int $period_year
 * @property int $period_month
 * @property Carbon $starts_on
 * @property Carbon $ends_on the last day; the meters in place then are read
 * @property string $status open / collecting / review / approved / locked / cancelled (status_definitions)
 * @property Carbon|null $locked_at
 * @property Carbon|null $created_at
 */
class ReadingPeriod extends Model
{
    use HasLifecycle;

    /** Statuses in which its readings are final, so the next period may open. */
    public const array SETTLED = ['approved', 'locked'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'locked_at' => 'datetime'];
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** @return HasMany<MeterReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(MeterReading::class);
    }

    /** @return HasMany<MeterReconciliation, $this> */
    public function reconciliations(): HasMany
    {
        return $this->hasMany(MeterReconciliation::class);
    }

    /**
     * The one that waits or stands; a rejected one no longer counts.
     *
     * @return HasOne<MeterReconciliation, $this, MeterReconciliation|null>
     */
    public function reconciliation(): HasOne
    {
        return $this->hasOne(MeterReconciliation::class)->where('status', '<>', 'rejected');
    }

    /**
     * The first and last day its meters may be read, around its last day
     * (config/metering.php) and never before it starts.
     *
     * @return array{string, string}
     */
    public function readingDays(): array
    {
        $first = $this->ends_on->copy()->subDays(config()->integer('metering.reading_days_before'));

        return [
            max($first->toDateString(), $this->starts_on->toDateString()),
            $this->ends_on->copy()->addDays(config()->integer('metering.reading_days_after'))->toDateString(),
        ];
    }

    /**
     * The meters in place on its last day, each with its reading of this period.
     *
     * @return Builder<MeterAssignment>
     */
    public function placements(): Builder
    {
        return MeterAssignment::query()->withReadingOf($this);
    }

    /**
     * Placements that ended in it before its last day without a closing
     * reading: nobody knows what the meter used there until then.
     *
     * @return Builder<MeterAssignment>
     */
    public function endedPlacements(): Builder
    {
        return MeterAssignment::query()->live()->where('building_id', $this->building_id)
            ->where('valid_to', '>=', $this->starts_on->toDateString())->where('valid_to', '<', $this->ends_on->toDateString())
            ->whereNull('closing_reading');
    }

    /**
     * How far the reading is: the meters to read, those read or not, and the
     * readings that wait for a decision (of any meter: each holds up approval).
     *
     * @return array{expected: int, read: int, missing: int, undecided: int}
     */
    public function progress(): array
    {
        $expected = $this->placements()->count();
        $missing = $this->placements()->where('meter_assignments.reading_state', 'missing')->count();

        return [
            'expected' => $expected,
            'read' => $expected - $missing,
            'missing' => $missing,
            'undecided' => DB::table('meter_readings')->where('reading_period_id', $this->id)->where('is_deleted', false)
                ->whereNotIn('status', ['approved', 'rejected', 'superseded'])->count(),
        ];
    }

    /**
     * Whether a reading of it still counts, so it cannot be cancelled.
     */
    public function hasStandingReadings(): bool
    {
        return DB::table('meter_readings')->where('reading_period_id', $this->id)->where('is_deleted', false)
            ->whereNotIn('status', ['rejected', 'superseded'])->exists();
    }
}
