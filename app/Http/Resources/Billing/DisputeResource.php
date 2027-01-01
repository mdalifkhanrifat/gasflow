<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\BillingDispute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A dispute as the API shows it; its author is null to who may not see them.
 *
 * @mixin BillingDispute
 */
class DisputeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $author = $this->author;

        return [
            'id' => $this->id,
            'dispute_no' => $this->dispute_no,
            'invoice' => $this->whenLoaded('invoice', fn (): array => [
                'id' => $this->invoice->public_id, 'invoice_no' => $this->invoice->invoice_no,
                'customer' => $this->invoice->customer_name_snapshot, 'flat' => $this->invoice->flat_code_snapshot,
            ]),
            'category' => $this->category,
            'description' => $this->description,
            'status' => $this->status,
            'resolution' => $this->resolution,
            'created_by' => $author === null ? null : ['id' => $author->public_id, 'name' => $author->name],
            'created_at' => $this->created_at->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
