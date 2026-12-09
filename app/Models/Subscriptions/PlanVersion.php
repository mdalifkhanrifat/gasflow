<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One price of a plan for a billing interval and a span of days (design 01
 * §10). A draft is edited freely; once offered its terms and features are
 * fixed (V7.36) and only its end may still be set, never before a
 * subscriber's start (V7.40). A new price is a new version: the server
 * numbers it above every version of the plan with the same interval.
 *
 * @property int $id
 * @property int $saas_plan_id
 * @property int $version_no
 * @property string $billing_interval monthly / yearly
 * @property string $price
 * @property string $currency
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to inclusive
 * @property int $trial_days
 * @property string $status draft / active / retired (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property int|null $running_subscriptions_count
 */
class PlanVersion extends Model
{
    use HasLifecycle, SoftDeletes;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version_no' => 'integer',
            'price' => 'decimal:2',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'trial_days' => 'integer',
        ];
    }

    /** @return BelongsTo<SaasPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SaasPlan::class, 'saas_plan_id');
    }

    /** @return HasMany<PlanFeature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    /** @return HasMany<BuildingSubscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(BuildingSubscription::class);
    }

    /**
     * Versions as a reader sees them (D75-7): drafts only for a catalogue manager.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, bool $managesCatalogue): void
    {
        if (! $managesCatalogue) {
            $query->where($query->qualifyColumn('status'), '<>', 'draft');
        }
    }
}
