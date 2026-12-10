<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\TableRequest;
use App\Models\Subscriptions\BuildingSubscription;

/**
 * The subscriptions of the context organization's own buildings
 * (subscription.view), newest first: searched by the building's name and
 * code, filtered by status, plan, interval and building (public id).
 */
class SubscriptionTableRequest extends TableRequest
{
    protected array $sortable = [
        'building' => 'subscription_buildings.name',
        'status' => 'building_subscriptions.status',
        'starts_at' => 'building_subscriptions.starts_at',
        'current_period_end' => 'building_subscriptions.current_period_end',
    ];

    protected ?string $defaultSort = '-starts_at';

    protected array $filterable = [
        'status' => 'building_subscriptions.status',
        'plan' => 'saas_plans.code',
        'billing_interval' => 'plan_versions.billing_interval',
        'building' => 'subscription_buildings.public_id',
    ];

    protected array $searchable = ['subscription_buildings.name', 'subscription_buildings.code'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', BuildingSubscription::class) ?? false;
    }
}
