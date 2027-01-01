<?php

namespace App\Http\Resources\Installations;

use App\Models\Installations\Installment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One part of an installation agreement and the bill it is on, if that is
 * not void. Load line.invoice.
 *
 * @mixin Installment
 */
class InstallmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invoice = $this->line?->invoice;

        return [
            'id' => $this->id,
            'no' => $this->installment_no,
            'due_on' => $this->due_date->toDateString(),
            'amount' => $this->amount,
            'paid' => $this->paid_amount,
            'status' => $this->status,
            'owed_directly' => $this->owed_directly ?? false,
            'invoice' => $invoice === null || $invoice->status === 'void' ? null
                : ['id' => $invoice->public_id, 'invoice_no' => $invoice->invoice_no, 'status' => $invoice->status],
        ];
    }
}
