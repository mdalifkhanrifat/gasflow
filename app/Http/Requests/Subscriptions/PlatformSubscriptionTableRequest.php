<?php

namespace App\Http\Requests\Subscriptions;

use App\Models\Subscriptions\BuildingSubscription;

/**
 * Every subscription on the platform (platform.subscription.view, D77):
 * the owner's listing, also searched by the owner organization's name and
 * code, filtered by it (public id) and sorted by its name.
 */
class PlatformSubscriptionTableRequest extends SubscriptionTableRequest
{
    protected array $sortable = [
        'building' => 'subscription_buildings.name',
        'organization' => 'subscription_buildings.organization_name',
        'status' => 'building_subscriptions.status',
        'starts_at' => 'building_subscriptions.starts_at',
        'current_period_end' => 'building_subscriptions.current_period_end',
    ];

    protected array $filterable = [
        'status' => 'building_subscriptions.status',
        'plan' => 'saas_plans.code',
        'billing_interval' => 'plan_versions.billing_interval',
        'building' => 'subscription_buildings.public_id',
        'organization' => 'subscription_buildings.organization_public_id',
    ];

    protected array $searchable = [
        'subscription_buildings.name',
        'subscription_buildings.code',
        'subscription_buildings.organization_name',
        'subscription_buildings.organization_code',
    ];

    public function authorize(): bool
    {
        return $this->user()?->can('viewPlatform', BuildingSubscription::class) ?? false;
    }
}
