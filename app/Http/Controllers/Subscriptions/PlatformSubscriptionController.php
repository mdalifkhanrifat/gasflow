<?php

namespace App\Http\Controllers\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\PlatformSubscriptionTableRequest;
use App\Http\Resources\Subscriptions\BuildingSubscriptionResource;
use App\Models\Subscriptions\BuildingSubscription;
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
            ->pluck('total', 'status')
            ->map(fn (mixed $total): int => (int) $total);

        return BuildingSubscriptionResource::collection($request->paginate(BuildingSubscription::forPlatform()))
            ->additional(['summary' => ['statuses' => (object) $statuses->all()]]);
    }
}
