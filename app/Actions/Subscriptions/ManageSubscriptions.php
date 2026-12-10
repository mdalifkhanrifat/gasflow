<?php

namespace App\Actions\Subscriptions;

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\PlanVersion;
use App\Models\Subscriptions\SubscriptionBuilding;
use App\Services\Lifecycle\StatusRegistry;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The platform's building subscriptions (platform.subscription.manage, D75,
 * D77). A building of a working organization takes one running subscription
 * on an offered version: a trial for the version's trial days, or active
 * for one period of its interval, on the building's calendar. The platform
 * moves statuses by hand (D75-2; renewals and the automatic lifecycle are
 * Phase 5E); a change of plan cancels the running subscription and starts
 * the new one with a new period the same moment (D75-3). The database holds
 * the same rules (V7.37, V7.40); the checks here answer with field errors in
 * the user's language.
 */
final class ManageSubscriptions
{
    private const string ENTITY = 'building_subscriptions';

    public function __construct(private readonly StatusRegistry $statuses) {}

    /**
     * @throws ValidationException
     */
    public function subscribe(SubscriptionBuilding $building, PlanVersion $version, bool $skipTrial = false): BuildingSubscription
    {
        $this->requireSubscribable($building);
        if (BuildingSubscription::query()->running()->where('building_id', $building->building_id)->exists()) {
            throw ValidationException::withMessages(['building' => __('subscriptions.subscription_running')]);
        }

        return $this->start($building, $version, $skipTrial);
    }

    /**
     * Moves a running subscription by hand along the allowed transitions. A
     * trial becoming active starts its first period now; grace needs its end;
     * back to active drops the grace end. Cancel and end times are stamped by
     * the database.
     *
     * @throws ValidationException
     */
    public function moveTo(BuildingSubscription $subscription, string $status, ?CarbonInterface $graceEndsAt = null): BuildingSubscription
    {
        if (! $this->statuses->canTransition(self::ENTITY, $subscription->status, $status)) {
            throw ValidationException::withMessages(['status' => __('subscriptions.subscription_status_not_allowed')]);
        }

        $dates = match ($status) {
            'active' => $subscription->status === 'trial'
                ? $this->firstPeriod($subscription, $this->building($subscription), $this->now())
                : ['grace_ends_at' => null],
            'grace' => ['grace_ends_at' => $this->graceEnd($graceEndsAt)],
            default => [],
        };
        $subscription->forceFill($dates);

        return $subscription->transitionTo($status);
    }

    /**
     * Whether a running subscription ends when its period (or trial) does.
     *
     * @throws ValidationException
     */
    public function cancelAtPeriodEnd(BuildingSubscription $subscription, bool $cancel): BuildingSubscription
    {
        $this->requireRunning($subscription);
        $subscription->forceFill(['cancel_at_period_end' => $cancel])->save();

        return $subscription->refresh();
    }

    /**
     * Another plan or price for the building, now: the running subscription
     * is cancelled and the new one starts active with a new period (no new
     * trial), in one transaction. Proration is Phase 5E's.
     *
     * @throws ValidationException
     */
    public function changePlan(BuildingSubscription $subscription, PlanVersion $version): BuildingSubscription
    {
        $this->requireRunning($subscription);
        if ($subscription->plan_version_id === $version->id) {
            throw ValidationException::withMessages(['plan_version_id' => __('subscriptions.subscription_same_version')]);
        }
        $building = $this->building($subscription);
        $this->requireSubscribable($building);
        $this->requireOffered($version, $this->now(), $building);

        return DB::transaction(function () use ($subscription, $building, $version): BuildingSubscription {
            $subscription->transitionTo('cancelled');

            return $this->start($building, $version, skipTrial: true);
        });
    }

    /**
     * @throws ValidationException
     */
    private function start(SubscriptionBuilding $building, PlanVersion $version, bool $skipTrial): BuildingSubscription
    {
        $now = $this->now();
        $this->requireOffered($version, $now, $building);

        $subscription = new BuildingSubscription;
        $subscription->forceFill(['building_id' => $building->building_id, 'plan_version_id' => $version->id, 'starts_at' => $now]);
        if ($version->trial_days > 0 && ! $skipTrial) {
            $subscription->forceFill([
                'status' => 'trial',
                'trial_ends_at' => $this->onCalendar($now, $building, fn (CarbonInterface $local) => $local->addDays($version->trial_days)),
            ]);
        } else {
            $subscription->forceFill(['status' => 'active', ...$this->period($version, $building, $now)]);
        }
        $subscription->save();

        return $subscription;
    }

    /**
     * @return array{current_period_start: CarbonInterface, current_period_end: CarbonInterface}
     */
    private function firstPeriod(BuildingSubscription $subscription, SubscriptionBuilding $building, CarbonInterface $from): array
    {
        return $this->period($subscription->planVersion, $building, $from);
    }

    /**
     * One period of the version's interval from the moment, on the building's
     * calendar (a month from the 31st ends on the month's last day).
     *
     * @return array{current_period_start: CarbonInterface, current_period_end: CarbonInterface}
     */
    private function period(PlanVersion $version, SubscriptionBuilding $building, CarbonInterface $from): array
    {
        return [
            'current_period_start' => $from,
            'current_period_end' => $this->onCalendar($from, $building, fn (CarbonInterface $local) => $version->billing_interval === 'yearly'
                ? $local->addYearNoOverflow()
                : $local->addMonthNoOverflow()),
        ];
    }

    /**
     * Moves the moment on the building's calendar, then back to the app's
     * timezone: timestamps are written without their offset.
     *
     * @param  Closure(CarbonInterface): CarbonInterface  $move
     */
    private function onCalendar(CarbonInterface $moment, SubscriptionBuilding $building, Closure $move): CarbonInterface
    {
        return $move($moment->copy()->setTimezone($building->timezone))->setTimezone($moment->getTimezone());
    }

    /**
     * @throws ValidationException
     */
    private function graceEnd(?CarbonInterface $graceEndsAt): CarbonInterface
    {
        if ($graceEndsAt === null || ! $graceEndsAt->isAfter($this->now())) {
            throw ValidationException::withMessages(['grace_ends_at' => __('subscriptions.subscription_grace_end_needed')]);
        }

        return $graceEndsAt;
    }

    /**
     * @throws ValidationException
     */
    private function requireSubscribable(SubscriptionBuilding $building): void
    {
        if ($building->is_deleted) {
            throw ValidationException::withMessages(['building' => __('subscriptions.subscription_building_deleted')]);
        }
        if ($this->statuses->find('organizations', $building->organization_status)?->impliesActive !== true) {
            throw ValidationException::withMessages(['building' => __('subscriptions.subscription_organization_not_working')]);
        }
    }

    /**
     * An offered version whose dates cover the day on the building's calendar.
     *
     * @throws ValidationException
     */
    private function requireOffered(PlanVersion $version, CarbonInterface $moment, SubscriptionBuilding $building): void
    {
        $day = $moment->copy()->setTimezone($building->timezone)->toDateString();
        if ($version->status !== 'active'
            || $version->effective_from->toDateString() > $day
            || ($version->effective_to !== null && $version->effective_to->toDateString() < $day)) {
            throw ValidationException::withMessages(['plan_version_id' => __('subscriptions.subscription_version_not_offered')]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function requireRunning(BuildingSubscription $subscription): void
    {
        if (! $subscription->is_active) {
            throw ValidationException::withMessages(['status' => __('subscriptions.subscription_ended')]);
        }
    }

    private function building(BuildingSubscription $subscription): SubscriptionBuilding
    {
        return SubscriptionBuilding::listing()->whereKey($subscription->building_id)->firstOrFail();
    }

    /**
     * Now, to the second: the database compares a period's end exactly.
     */
    private function now(): CarbonInterface
    {
        return now()->startOfSecond();
    }
}
