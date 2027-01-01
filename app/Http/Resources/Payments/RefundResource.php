<?php

namespace App\Http\Resources\Payments;

use App\Models\Payments\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A refund as the API shows it; in a list with its payment (load that with
 * names()). People are null to who may not see them.
 *
 * @mixin Refund
 */
class RefundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        [$author, $approver] = [$this->author, $this->approver];

        return [
            'id' => $this->id,
            'refund_no' => $this->refund_no,
            'payment' => $this->whenLoaded('payment', fn (): array => [
                'id' => $this->payment->public_id, 'payment_no' => $this->payment->payment_no, 'customer' => $this->payment->customer_name,
            ]),
            'amount' => $this->amount,
            'reason' => $this->reason,
            'status' => $this->status,
            'created_by' => $author === null ? null : ['id' => $author->public_id, 'name' => $author->name],
            'created_at' => $this->created_at->toIso8601String(),
            'approved_by' => $approver === null ? null : ['id' => $approver->public_id, 'name' => $approver->name],
            'approved_at' => $this->approved_at?->toIso8601String(),
            'method' => $this->method,
            'reference' => $this->provider_reference,
            'given_at' => $this->processed_at?->toIso8601String(),
        ];
    }
}
