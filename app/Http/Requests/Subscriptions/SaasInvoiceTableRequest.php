<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\TableRequest;
use App\Models\Subscriptions\BuildingSubscription;

/**
 * The SaaS invoices of the context organization's own buildings
 * (subscription.view), newest first: searched by the invoice number and the
 * building's name and code, filtered by status, plan, building (public id)
 * and subscription.
 */
class SaasInvoiceTableRequest extends TableRequest
{
    protected array $sortable = [
        'invoice_no' => 'saas_invoices.invoice_no',
        'building' => 'subscription_buildings.name',
        'status' => 'saas_invoices.status',
        'total' => 'saas_invoices.total',
        'due' => 'invoice_balance.due',
        'issued_at' => 'saas_invoices.issued_at',
        'due_at' => 'saas_invoices.due_at',
    ];

    protected ?string $defaultSort = '-issued_at';

    protected array $filterable = [
        'status' => 'saas_invoices.status',
        'plan' => 'saas_plans.code',
        'building' => 'subscription_buildings.public_id',
        'subscription' => 'saas_invoices.building_subscription_id',
    ];

    protected array $searchable = ['saas_invoices.invoice_no', 'subscription_buildings.name', 'subscription_buildings.code'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'filter.subscription' => ['nullable', 'regex:/^\d+(,\d+)*$/']];
    }

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', BuildingSubscription::class) ?? false;
    }
}
