<?php

namespace App\Models\Subscriptions;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
 * @property Carbon|null $current_period_start
 * @property Carbon|null $current_period_end
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $grace_ends_at
 * @property bool $cancel_at_period_end
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $ended_at
 * @property string|null $building_public_id listings only (forPlatform(), ofOrganization())
 * @property string|null $building_code
 * @property string|null $building_name
 * @property string|null $building_city
 * @property bool|null $building_is_deleted
 * @property string|null $organization_public_id forPlatform() only
 * @property string|null $organization_code
 * @property string|null $organization_name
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
            'building_is_deleted' => 'boolean',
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
     * Every subscription on the platform (platform.subscription.view, D77),
     * with its building and owner named by the integrity lookup
     * platform_subscription_buildings(): the platform sees no building row
     * outside an organization context. Subscriptions themselves stay under
     * their row-level security.
     *
     * @return Builder<self>
     */
    public static function forPlatform(): Builder
    {
        return self::listing(
            DB::raw('platform_subscription_buildings() as subscription_buildings'),
            'subscription_buildings.building_id',
            ['subscription_buildings.organization_public_id', 'subscription_buildings.organization_code', 'subscription_buildings.organization_name'],
        );
    }

    /**
     * One subscription as the platform's listing gives it, or a 404 when the
     * platform cannot see it.
     */
    public static function listedForPlatform(int $id): self
    {
        return self::forPlatform()->whereKey($id)->firstOrFail();
    }

    /**
     * The subscriptions of the buildings the organization owns (not those
     * it is granted), for its holder of subscription.view.
     *
     * @return Builder<self>
     */
    public static function ofOrganization(int $organizationId): Builder
    {
        return self::listing('buildings as subscription_buildings', 'subscription_buildings.id')
            ->where('subscription_buildings.tenant_organization_id', $organizationId);
    }

    /**
     * Subscriptions joined to their building (as subscription_buildings) and
     * plan (plan_versions, saas_plans), so a listing can search, filter and
     * sort on them; the version and plan are also loaded as models.
     *
     * @param  list<string>  $extraColumns
     * @return Builder<self>
     */
    private static function listing(mixed $buildings, string $buildingKey, array $extraColumns = []): Builder
    {
        return self::query()
            ->live()
            ->join($buildings, fn (JoinClause $join) => $join->on($buildingKey, '=', 'building_subscriptions.building_id'))
            ->join('plan_versions', 'plan_versions.id', '=', 'building_subscriptions.plan_version_id')
            ->join('saas_plans', 'saas_plans.id', '=', 'plan_versions.saas_plan_id')
            ->select([
                'building_subscriptions.*',
                'subscription_buildings.public_id as building_public_id',
                'subscription_buildings.code as building_code',
                'subscription_buildings.name as building_name',
                'subscription_buildings.city as building_city',
                'subscription_buildings.is_deleted as building_is_deleted',
                ...$extraColumns,
            ])
            ->with('planVersion.plan');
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
