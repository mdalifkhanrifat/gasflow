<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invoice as the API shows it, with the days of its cycle. One alone, or
 * listed with its lines, also has its lines, credit notes, disputes, what was paid and what is still due.
 *
 * @mixin Invoice
 */
class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $balance = $this->relationLoaded('creditNotes') ? $this->balance() : null;

        $writtenOff = $this->status === 'written_off';

        return [
            'id' => $this->public_id,
            'billing_cycle_id' => $this->billing_cycle_id,
            'starts_on' => $this->cycle->starts_on->toDateString(),
            'ends_on' => $this->cycle->ends_on->toDateString(),
            'invoice_no' => $this->invoice_no,
            'vendor' => $this->gas_vendor_name_snapshot,
            'customer_id' => $this->customer_id,
            'customer' => $this->customer_name_snapshot,
            'flat' => $this->flat_code_snapshot,
            'meter_number' => $this->meter_number_snapshot,
            'unit' => $this->unit_snapshot,
            'previous_reading' => $this->previous_reading,
            'current_reading' => $this->current_reading,
            'consumption' => $this->consumption,
            'currency' => $this->currency,
            'total' => $this->total,
            'status' => $this->shownStatus(),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'due_at' => $this->due_at?->toIso8601String(),
            'lines' => InvoiceLineResource::collection($this->whenLoaded('lines')),
            'credited' => $this->when($balance !== null, fn () => $balance['credited'] ?? null),
            'paid' => $this->when($balance !== null, fn () => $balance['paid'] ?? null),
            'due' => $this->when($balance !== null, fn () => $writtenOff ? '0.00' : ($balance['due'] ?? null)),
            'written_off' => $this->when($balance !== null && $writtenOff, fn () => $balance['due'] ?? null),
            'credit_notes' => CreditNoteResource::collection($this->whenLoaded('creditNotes')),
            'disputes' => DisputeResource::collection($this->whenLoaded('disputes')),
        ];
    }
}
