<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invoice as the API shows it, with the days of its cycle, and its lines
 * when they are loaded.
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
        return [
            'id' => $this->public_id,
            'billing_cycle_id' => $this->billing_cycle_id,
            'starts_on' => $this->cycle->starts_on->toDateString(),
            'ends_on' => $this->cycle->ends_on->toDateString(),
            'invoice_no' => $this->invoice_no,
            'vendor' => $this->gas_vendor_name_snapshot,
            'customer' => $this->customer_name_snapshot,
            'flat' => $this->flat_code_snapshot,
            'meter_number' => $this->meter_number_snapshot,
            'unit' => $this->unit_snapshot,
            'previous_reading' => $this->previous_reading,
            'current_reading' => $this->current_reading,
            'consumption' => $this->consumption,
            'currency' => $this->currency,
            'total' => $this->total,
            'status' => $this->status,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'due_at' => $this->due_at?->toIso8601String(),
            'lines' => InvoiceLineResource::collection($this->whenLoaded('lines')),
        ];
    }
}
