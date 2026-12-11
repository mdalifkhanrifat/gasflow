<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\SaasInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A SaaS invoice as a listing gives it: amounts, what its succeeded
 * payments paid and what it still owes (saas_invoice_balance()), its
 * subscription, building and plan; the owner organization only in the
 * platform's listing, the payments only when loaded. Times in ISO 8601.
 *
 * @mixin SaasInvoice
 */
class SaasInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $version = $this->planVersion;

        return [
            'id' => $this->id,
            'invoice_no' => $this->invoice_no,
            'status' => $this->status,
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'tax_total' => $this->tax_total,
            'total' => $this->total,
            'paid' => $this->paid_amount,
            'due' => $this->due_amount,
            'issued_at' => $this->issued_at->toIso8601String(),
            'due_at' => $this->due_at?->toIso8601String(),
            'subscription' => ['id' => $this->building_subscription_id, 'status' => $this->subscription_status],
            'building' => [
                'id' => $this->building_public_id,
                'code' => $this->building_code,
                'name' => $this->building_name,
                'is_deleted' => $this->building_is_deleted,
            ],
            'organization' => $this->when(
                array_key_exists('organization_public_id', $this->getAttributes()),
                fn (): array => ['id' => $this->organization_public_id, 'code' => $this->organization_code, 'name' => $this->organization_name],
            ),
            'plan' => [
                'code' => $version->plan->code,
                'name' => $version->plan->translated('name'),
            ],
            'version' => [
                'id' => $version->id,
                'version_no' => $version->version_no,
                'billing_interval' => $version->billing_interval,
            ],
            'payments' => SaasPaymentResource::collection($this->whenLoaded('payments')),
        ];
    }
}
