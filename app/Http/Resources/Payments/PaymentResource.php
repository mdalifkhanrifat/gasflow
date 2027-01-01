<?php

namespace App\Http\Resources\Payments;

use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAllocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment as the API shows it, with what is on bills and what is left as
 * an advance; one alone also has the bills and refunds. Load it with names().
 *
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $allocated = bcadd($this->allocated_amount ?? '0', '0', 2);
        $receiver = $this->receiver;

        return [
            'id' => $this->public_id,
            'payment_no' => $this->payment_no,
            'vendor' => $this->vendor_name,
            'customer' => ['id' => $this->customer_id, 'name' => $this->customer_name],
            'amount' => $this->amount,
            'currency' => $this->currency,
            'method' => $this->method,
            'reference' => $this->reference,
            'received_at' => $this->received_at?->toIso8601String(),
            'received_by' => $receiver === null ? null : ['id' => $receiver->public_id, 'name' => $receiver->name],
            'notes' => $this->notes,
            'status' => $this->status,
            'allocated' => $allocated,
            'unallocated' => $this->status === 'succeeded' ? $this->unallocated_amount : '0.00',
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn (PaymentAllocation $share): array => [
                'invoice' => $share->invoice === null ? null : ['id' => $share->invoice->public_id, 'invoice_no' => $share->invoice->invoice_no],
                'installment' => $share->installment === null ? null
                    : ['id' => $share->installment->id, 'no' => $share->installment->installment_no, 'agreement_no' => $share->installment->agreement?->agreement_no],
                'amount' => $share->amount, 'status' => $share->status,
            ])->all()),
            'refunds' => RefundResource::collection($this->whenLoaded('refunds')),
        ];
    }
}
