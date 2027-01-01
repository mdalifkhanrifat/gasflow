<?php

namespace App\Models\Supply;

use App\Models\Concerns\HasLifecycle;
use App\Models\Metering\Meter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a meter showed when the gas changed, fixed once the change is
 * verified or cancelled. It splits the use of the month and is not counted
 * as use itself (meter_use_points(), V7.66).
 *
 * @property int $id
 * @property int $supply_change_id
 * @property int $building_id
 * @property int $meter_id
 * @property string $reading
 */
class SupplyChangeReading extends Model
{
    use HasLifecycle;

    /** @return BelongsTo<Meter, $this> */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }
}
