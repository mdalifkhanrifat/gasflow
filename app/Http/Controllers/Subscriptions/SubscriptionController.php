<?php

namespace App\Http\Controllers\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\SubscriptionTableRequest;
use App\Http\Resources\Subscriptions\BuildingSubscriptionResource;
use App\Models\Subscriptions\BuildingSubscription;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SubscriptionController extends Controller
{
    /**
     * The subscriptions of the buildings the context organization owns,
     * running and ended, for its holder of subscription.view. Scoped by the
     * application, not only by row-level security.
     */
    public function index(SubscriptionTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return BuildingSubscriptionResource::collection($request->paginate(BuildingSubscription::ofOrganization($organization->id)));
    }
}
