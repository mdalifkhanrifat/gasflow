<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSubscriptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdateSubscriptionRenewalRequest;
use App\Http\Resources\Subscriptions\BuildingSubscriptionResource;
use App\Models\Subscriptions\BuildingSubscription;

class PlatformSubscriptionRenewalController extends Controller
{
    /**
     * Whether a running subscription ends with its period (or trial); the
     * end itself is Phase 5E's lifecycle job.
     */
    public function update(UpdateSubscriptionRenewalRequest $request, ManageSubscriptions $subscriptions, int $subscription): BuildingSubscriptionResource
    {
        $subscriptions->cancelAtPeriodEnd(BuildingSubscription::listedForPlatform($subscription), $request->boolean('cancel_at_period_end'));

        return BuildingSubscriptionResource::make(BuildingSubscription::listedForPlatform($subscription));
    }
}
