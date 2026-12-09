<?php

namespace App\Models\Subscriptions;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A building's subscription to a plan version (design 01 §10, V7.37/V7.40).
 * One running subscription per building; its dates follow its status. Read
 * by the platform (platform.subscription.view) and by the building's owner
 * (subscription.view), written only by the platform.
 *
 * @property int $id
 * @property int $building_id
 * @property int $plan_version_id
 * @property string $status trial / active / past_due / grace / cancelled / expired
 * @property Carbon $starts_at
 * @property bool $is_active running (trial, active, past_due, grace)
 * @property bool $is_deleted
 */
class BuildingSubscription extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'trial_ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'ended_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
        ];
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    /**
     * Subscriptions still running: the status keeps them on (is_active).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->active();
    }
}
