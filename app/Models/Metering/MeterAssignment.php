<?php

namespace App\Models\Metering;

use App\Models\Buildings\Flat;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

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
     * Its flat, a deleted one too: history keeps the code.
     *
     * @return BelongsTo<Flat, $this>
     */
    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class)->withTrashed();
    }
}
