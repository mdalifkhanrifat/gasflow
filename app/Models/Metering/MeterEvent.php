<?php

namespace App\Models\Metering;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What happened to a meter (V7.54), kept as written; the database names the
 * context user as its recorder. A removed or replaced meter gets no new
 * event, so its last one is written before the status. Reached only through
 * its meter.
 *
 * @property int $id
 * @property int $meter_id
 * @property string $event_type installed / replaced / reset / rollover / verified / fault_reported / removed
 * @property Carbon $event_at the start of its day in the building's timezone, when only the day is known
 * @property string|null $reading_at_event
 * @property string|null $reason
 */
class MeterEvent extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['event_at' => 'datetime', 'reading_at_event' => 'decimal:6'];
    }

    /** @return BelongsTo<Meter, $this> */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }
}
