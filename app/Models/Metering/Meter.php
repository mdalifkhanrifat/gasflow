<?php

namespace App\Models\Metering;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A gas meter of a building (design 01, V7.54), reached only through its
 * building: who reads and writes it is BuildingPolicy::viewMeters() and
 * manageMeters(). It never changes building or type, and ends removed or
 * replaced for good.
 *
 * @property int $id
 * @property int $building_id
 * @property string $meter_number unique in the building
 * @property string|null $serial_number
 * @property string $meter_type code of a MeterType
 * @property string $measurement_unit one of UNITS
 * @property string $meter_factor
 * @property string $initial_reading
 * @property string|null $rollover_max the highest reading before it starts again at 0
 * @property Carbon|null $installed_at the first day it was placed
 * @property string $status active / inactive / faulty / removed / replaced (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property int|null $placement_id with withPlacement(): its open-ended placement
 * @property string|null $placement_from with withPlacement()
 * @property int|null $placement_flat_id with withPlacement(): null for a meter of the building itself
 * @property string|null $placement_flat_code with withPlacement()
 */
class Meter extends Model
{
    use HasLifecycle, SoftDeletes;

    public const array UNITS = ['m3'];

    /** What consumption is computed from: fixed once the meter was placed or read. */
    public const array MEASURING = ['measurement_unit', 'meter_factor', 'initial_reading', 'rollover_max'];

    /** Statuses a meter never leaves. */
    public const array ENDED = ['removed', 'replaced'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'meter_factor' => 'decimal:6', 'initial_reading' => 'decimal:6', 'rollover_max' => 'decimal:6',
            'installed_at' => 'date',
        ];
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** @return HasMany<MeterAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(MeterAssignment::class);
    }

    /** @return HasMany<MeterEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(MeterEvent::class);
    }

    /**
     * Whom it was billed to over time, in all its places.
     *
     * @return HasManyThrough<MeterHandover, MeterAssignment, $this>
     */
    public function handovers(): HasManyThrough
    {
        return $this->hasManyThrough(MeterHandover::class, MeterAssignment::class);
    }

    /** @return HasMany<MeterReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(MeterReading::class);
    }

    /**
     * Where it was on that day, if anywhere.
     */
    public function placementOn(string $day): ?MeterAssignment
    {
        return $this->assignments()->live()->where('valid_from', '<=', $day)
            ->where(fn ($days) => $days->whereNull('valid_to')->orWhere('valid_to', '>=', $day))->first();
    }

    /**
     * The last reading known at the start of that day, from readings,
     * handovers, placements and supply changes (meter_reading_points()).
     */
    public function lastKnownReading(string $day): string
    {
        return (string) DB::scalar(
            'select round(coalesce((select reading from meter_reading_points(?) where point_on <= ? order by point_on desc limit 1), ?::numeric), 6)',
            [$this->id, $day, $this->initial_reading],
        );
    }

    /**
     * The last reading up to that day that its use is counted from: not one
     * taken at a supply change, which only splits the use (meter_use_points()).
     */
    public function lastCountedReading(string $day): string
    {
        return (string) DB::scalar(
            'select round(coalesce((select reading from meter_use_points(?) where point_on <= ? order by point_on desc limit 1), ?::numeric), 6)',
            [$this->id, $day, $this->initial_reading],
        );
    }

    /**
     * The first reading known after that day, or null.
     */
    public function nextKnownReading(string $day): ?string
    {
        $reading = DB::scalar('select reading from meter_reading_points(?) where point_on > ? order by point_on limit 1', [$this->id, $day]);

        return $reading === null ? null : (string) $reading;
    }

    /**
     * Why a reading at the start of that day cannot be right beside those
     * known around it, or null when it can.
     */
    public function misfit(string $day, string $reading): ?string
    {
        $before = $this->lastKnownReading($day);
        $after = $this->nextKnownReading($day);

        $odd = match (true) {
            $this->consumption($before, $reading) === null => __('metering.handover_reading_below', ['reading' => (string) (float) $before]),
            $after !== null && $this->consumption($reading, $after) === null => __('metering.reading_above_next', ['reading' => (string) (float) $after]),
            default => null,
        };

        return is_string($odd) ? $odd : null;
    }

    /**
     * What it measured from one reading to the next, or null when it went
     * down without starting again at 0 (meter_consumption()).
     */
    public function consumption(string $from, string $to): ?string
    {
        $consumption = DB::scalar('select meter_consumption(?::numeric, ?::numeric, ?::numeric, ?::numeric)', [$from, $to, $this->meter_factor, $this->rollover_max]);

        return $consumption === null ? null : (string) $consumption;
    }

    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED, true);
    }

    public function hasReadings(): bool
    {
        return DB::table('meter_readings')->where('meter_id', $this->id)->where('is_deleted', false)->exists();
    }

    /**
     * Whether it was ever placed or read, so MEASURING is fixed.
     */
    public function isInUse(): bool
    {
        return $this->assignments()->exists() || $this->hasReadings();
    }

    /**
     * With its open-ended placement and that flat's code (a meter has one
     * at most).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withPlacement(Builder $query): void
    {
        $query->leftJoin('meter_assignments as placement', fn ($join) => $join->on('placement.meter_id', '=', 'meters.id')
            ->whereNull('placement.valid_to')->where('placement.is_deleted', false))
            ->leftJoin('flats as placement_flat', 'placement_flat.id', '=', 'placement.flat_id')
            ->select('meters.*', 'placement.id as placement_id', 'placement.valid_from as placement_from',
                'placement.flat_id as placement_flat_id', 'placement_flat.code as placement_flat_code');
    }
}
