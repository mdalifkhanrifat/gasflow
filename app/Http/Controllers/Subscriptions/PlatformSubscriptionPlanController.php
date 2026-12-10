<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSubscriptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\ChangeSubscriptionPlanRequest;
use App\Http\Resources\Subscriptions\BuildingSubscriptionResource;
use App\Models\Subscriptions\BuildingSubscription;
use Illuminate\Http\JsonResponse;

class PlatformSubscriptionPlanController extends Controller
{
    /**
     * Another plan version for the building now (D75-3): the running
     * subscription is cancelled and the answer is the new one.
     */
    public function store(ChangeSubscriptionPlanRequest $request, ManageSubscriptions $subscriptions, int $subscription): JsonResponse
    {
        $next = $subscriptions->changePlan(BuildingSubscription::listedForPlatform($subscription), $request->planVersion());

        return BuildingSubscriptionResource::make(BuildingSubscription::listedForPlatform($next->id))
            ->response()
            ->setStatusCode(201);
    }
}
