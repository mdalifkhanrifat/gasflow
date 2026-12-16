<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A setup task of a building (System Setup, module.system_setup), reached
 * only through its building: who reads and writes it is
 * BuildingPolicy::viewSetup() and manageSetup(). It follows its transitions;
 * completing it stamps the time and the current user once (V7.50).
 *
 * @property int $id
 * @property int $building_id
 * @property string $setup_area_code
 * @property int|null $pipeline_zone_id a zone of the same building
 * @property string $title
 * @property int|null $assigned_user_id someone who can access the building
 * @property Carbon|null $due_date
 * @property Carbon|null $completed_at
 * @property int|null $completed_by
 * @property string|null $notes
 * @property string $status pending / in_progress / blocked / completed / cancelled
 * @property Carbon|null $created_at
 */
class SetupTask extends Model
{
    use HasLifecycle, SoftDeletes;

    /** Statuses a task is still worked on in. */
    public const array OPEN_STATUSES = ['pending', 'in_progress', 'blocked'];

    protected $table = 'building_setup_tasks';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['due_date' => 'date', 'completed_at' => 'datetime'];
    }

    /** @return BelongsTo<SetupArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(SetupArea::class, 'setup_area_code');
    }

    /** @return BelongsTo<PipelineZone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(PipelineZone::class, 'pipeline_zone_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
