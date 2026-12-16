<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSubscriptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\CreateSubscriptionRequest;
use App\Http\Requests\Subscriptions\PlatformSubscriptionTableRequest;
use App\Http\Resources\Subscriptions\BuildingSubscriptionResource;
use App\Models\Subscriptions\BuildingSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PlatformSubscriptionController extends Controller
{
    /**
     * Every building subscription on the platform (D77), with its building
     * and owner, and beside the page the number of subscriptions per status
     * on the whole platform; for platform.subscription.view, without an
     * organization context. One building's history is filter[building].
     */
    public function index(PlatformSubscriptionTableRequest $request): AnonymousResourceCollection
    {
        $statuses = BuildingSubscription::query()->live()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->orderBy('status')
            ->pluck('total', 'status')
            ->map(fn (mixed $total): int => (int) $total);

        return BuildingSubscriptionResource::collection($request->paginate(BuildingSubscription::forPlatform()))
            ->additional(['summary' => ['statuses' => (object) $statuses->all()]]);
    }

    /**
     * Subscribes a building to an offered plan version (platform.subscription.manage):
     * a trial for the version's trial days, else (or with skip_trial) one active period.
     */
    public function store(CreateSubscriptionRequest $request, ManageSubscriptions $subscriptions): JsonResponse
    {
        $subscription = $subscriptions->subscribe($request->building(), $request->planVersion(), $request->boolean('skip_trial'));

        return BuildingSubscriptionResource::make(BuildingSubscription::listedForPlatform($subscription->id))
            ->response()
            ->setStatusCode(201);
    }
}
