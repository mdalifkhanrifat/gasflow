<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A flat of a building (design 01 §4.1), reached only through its building:
 * who reads and writes it is BuildingPolicy::viewFlats() and manageFlats().
 * It never moves to another building (V7.44).
 *
 * @property int $id
 * @property int $building_id
 * @property string $code unique in the building
 * @property string|null $floor_label
 * @property string|null $area_sqft
 * @property string $status active / inactive / under_maintenance (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 */
class Flat extends Model
{
    use HasLifecycle, SoftDeletes;

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** @return HasMany<FlatOccupancy, $this> */
    public function occupancies(): HasMany
    {
        return $this->hasMany(FlatOccupancy::class);
    }
}
