<?php

namespace App\Http\Requests\Concerns;

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\PlanVersion;
use Illuminate\Validation\ValidationException;

/**
 * What every write on building subscriptions shares
 * (platform.subscription.manage, D77): the permission and the plan version
 * it names, answered as a field error when unknown.
 */
trait ManagesSubscriptions
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', BuildingSubscription::class) ?? false;
    }

    /**
     * @throws ValidationException
     */
    public function planVersion(): PlanVersion
    {
        return PlanVersion::query()->find($this->integer('plan_version_id'))
            ?? throw ValidationException::withMessages(['plan_version_id' => __('subscriptions.subscription_version_not_offered')]);
    }
}
