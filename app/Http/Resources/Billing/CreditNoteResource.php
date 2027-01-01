<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\CreditNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A credit note as the API shows it; people are null to who may not see them.
 *
 * @mixin CreditNote
 */
class CreditNoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        [$author, $approver] = [$this->author, $this->approver];

        return [
            'id' => $this->id,
            'credit_note_no' => $this->credit_note_no,
            'invoice' => $this->whenLoaded('invoice', fn (): array => [
                'id' => $this->invoice->public_id, 'invoice_no' => $this->invoice->invoice_no,
                'customer' => $this->invoice->customer_name_snapshot, 'flat' => $this->invoice->flat_code_snapshot,
            ]),
            'amount' => $this->amount,
            'reason' => $this->reason,
            'status' => $this->status,
            'created_by' => $author === null ? null : ['id' => $author->public_id, 'name' => $author->name],
            'created_at' => $this->created_at->toIso8601String(),
            'approved_by' => $approver === null ? null : ['id' => $approver->public_id, 'name' => $approver->name],
            'approved_at' => $this->approved_at?->toIso8601String(),
        ];
    }
}
