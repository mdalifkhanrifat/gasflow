<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasTranslations;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A SaaS package sold per building (design 01 §10): its versions carry the
 * price and the features, its templates the default features of a new
 * version. Plans follow draft -> active -> retired (V7.36); the code is fixed
 * and is the plan's key in URLs and the API. Drafts and templates are read
 * only with platform.catalogue.manage (V7.40).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property array<string, array<string, string>> $translations
 * @property string $status draft / active / retired (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 * @property int|null $running_subscriptions_count
 */
class SaasPlan extends Model
{
    use HasLifecycle, HasTranslations, SoftDeletes;

    protected $table = 'saas_plans';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['translations' => 'array'];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /** @return HasMany<PlanVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    /** @return HasMany<PlanFeatureTemplate, $this> */
    public function templates(): HasMany
    {
        return $this->hasMany(PlanFeatureTemplate::class);
    }

    /** @return HasManyThrough<BuildingSubscription, PlanVersion, $this> */
    public function subscriptions(): HasManyThrough
    {
        return $this->hasManyThrough(BuildingSubscription::class, PlanVersion::class);
    }

    /**
     * The plan catalogue as the user may read it: drafts and templates with
     * platform.catalogue.manage, subscriber counts with
     * platform.subscription.view.
     *
     * @return Builder<static>
     */
    public static function catalogueFor(User $user): Builder
    {
        return static::query()->catalogue(
            $user->can('platform.catalogue.manage'),
            $user->can('platform.subscription.view'),
        );
    }

    /**
     * One plan of the catalogue by its code, as the user may read it.
     *
     * @throws ModelNotFoundException<self> for a plan the user may not read
     */
    public static function readableBy(User $user, string $code): self
    {
        return self::catalogueFor($user)->where('code', $code)->firstOrFail();
    }

    /**
     * Plans as a reader sees them (D75-7, the same rule as row-level
     * security): drafts only for a catalogue manager.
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

    /**
     * Plans with what the plan catalogue shows: versions (by interval, newest
     * first) and their features; for a catalogue manager also drafts and the
     * default feature templates; with subscriber counts, each version's
     * running subscriptions (platform only, D75-4).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function catalogue(Builder $query, bool $managesCatalogue, bool $withSubscriberCounts): void
    {
        $query->visibleTo($managesCatalogue)
            ->orderBy($query->qualifyColumn('id'))
            ->with([
                'versions' => function (Relation $versions) use ($managesCatalogue, $withSubscriberCounts): void {
                    /** @var Builder<PlanVersion> $builder */
                    $builder = $versions->getQuery();
                    $builder->visibleTo($managesCatalogue)
                        ->orderBy('billing_interval')
                        ->orderByDesc('version_no')
                        ->with(['features' => fn (Relation $features) => $features->orderBy('feature_code')]);
                    if ($withSubscriberCounts) {
                        $builder->withCount(self::runningSubscriptionsCount());
                    }
                },
            ]);

        if ($withSubscriberCounts) {
            $query->withCount(self::runningSubscriptionsCount());
        }
        if ($managesCatalogue) {
            $query->with(['templates' => fn (Relation $templates) => $templates->orderBy('feature_code')]);
        }
    }

    /**
     * The count of running subscriptions under the name the resources read.
     *
     * @return array<string, callable>
     */
    private static function runningSubscriptionsCount(): array
    {
        return [
            'subscriptions as running_subscriptions_count' => static function (Builder $subscriptions): void {
                /** @var Builder<BuildingSubscription> $subscriptions */
                $subscriptions->running();
            },
        ];
    }
}
