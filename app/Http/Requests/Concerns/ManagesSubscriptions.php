<?php

namespace App\Http\Requests\Concerns;

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\PlanVersion;
use Illuminate\Validation\ValidationException;

/**
 * What every write on building subscriptions and SaaS invoices shares
 * (platform.subscription.manage, D77): the permission, the plan version it
 * names (a field error when unknown) and amounts to two decimals.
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

    /**
     * A validated amount (decimal:0,2) as a string with two decimals; none is 0.00.
     *
     * @return numeric-string
     */
    public function money(string $key): string
    {
        $value = $this->filled($key) ? $this->string($key)->toString() : '0';

        return bcadd(is_numeric($value) ? $value : '0', '0', 2);
    }
}
