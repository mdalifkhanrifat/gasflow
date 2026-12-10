<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSubscriptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdateSubscriptionStatusRequest;
use App\Http\Resources\Subscriptions\BuildingSubscriptionResource;
use App\Models\Subscriptions\BuildingSubscription;
use Illuminate\Support\Facades\Date;

class PlatformSubscriptionStatusController extends Controller
{
    /**
     * Moves a subscription by hand along the allowed transitions (D75-2):
     * a trial becoming active starts its period, grace takes its end.
     */
    public function update(UpdateSubscriptionStatusRequest $request, ManageSubscriptions $subscriptions, int $subscription): BuildingSubscriptionResource
    {
        $record = BuildingSubscription::listedForPlatform($subscription);
        $graceEndsAt = $request->filled('grace_ends_at') ? Date::parse($request->string('grace_ends_at')->toString()) : null;
        $subscriptions->moveTo($record, $request->string('status')->toString(), $graceEndsAt);

        return BuildingSubscriptionResource::make(BuildingSubscription::listedForPlatform($subscription));
    }
}
