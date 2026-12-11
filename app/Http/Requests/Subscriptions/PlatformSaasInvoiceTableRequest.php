<?php

namespace App\Http\Requests\Subscriptions;

use App\Models\Subscriptions\BuildingSubscription;

/**
 * Every SaaS invoice on the platform (platform.subscription.view): the
 * owner's listing, also searched by the owner organization's name and code,
 * filtered by it (public id) and sorted by its name.
 */
class PlatformSaasInvoiceTableRequest extends SaasInvoiceTableRequest
{
    protected array $sortable = [
        'invoice_no' => 'saas_invoices.invoice_no',
        'building' => 'subscription_buildings.name',
        'organization' => 'subscription_buildings.organization_name',
        'status' => 'saas_invoices.status',
        'total' => 'saas_invoices.total',
        'due' => 'invoice_balance.due',
        'issued_at' => 'saas_invoices.issued_at',
        'due_at' => 'saas_invoices.due_at',
    ];

    protected array $filterable = [
        'status' => 'saas_invoices.status',
        'plan' => 'saas_plans.code',
        'building' => 'subscription_buildings.public_id',
        'organization' => 'subscription_buildings.organization_public_id',
        'subscription' => 'saas_invoices.building_subscription_id',
    ];

    protected array $searchable = [
        'saas_invoices.invoice_no',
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
