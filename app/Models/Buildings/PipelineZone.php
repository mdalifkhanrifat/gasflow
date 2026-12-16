<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A pipeline zone of a building (System Setup, module.system_setup), reached
 * only through its building: who reads and writes it is
 * BuildingPolicy::viewSetup() and manageSetup(). It never moves to another
 * building, and it is not hidden while it has an open setup task (V7.50).
 *
 * @property int $id
 * @property int $building_id
 * @property string $code unique in the building, deleted zones included
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 */
class PipelineZone extends Model
{
    use HasLifecycle, SoftDeletes;

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
