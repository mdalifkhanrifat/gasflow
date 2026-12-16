<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An owner of a building for a time (design 01 §4.1, V7.48), with an
 * optional share. A change of owner ends the old row and adds a new one; the
 * rows are history and never deleted. Reached only through its building:
 * BuildingPolicy::viewOwnership() and manageOwnership().
 *
 * @property int $id
 * @property int $building_id
 * @property int|null $owner_organization_id
 * @property string $owner_name
 * @property string|null $contact_phone
 * @property string|null $ownership_share percent, 0–100; the owners hold at most 100% on a day
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to the last day; null: open-ended
 * @property string $status
 * @property Carbon|null $created_at
 */
class BuildingOwnership extends Model
{
    use HasLifecycle;

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date'];
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
