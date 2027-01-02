<?php

namespace App\Http\Resources\Portal;

use App\Http\Resources\Billing\InvoiceLineResource;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A bill as anyone with its link sees it: what it bills and what is still
 * due. No phone, address, id or other bill (owner, 2027-01-02).
 *
 * @mixin Invoice
 */
class GuestInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $balance = $this->balance();

        return [
            'invoice_no' => $this->invoice_no,
            'starts_on' => $this->cycle->starts_on->toDateString(),
            'ends_on' => $this->cycle->ends_on->toDateString(),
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
            'credited' => $balance['credited'],
            'paid' => $balance['paid'],
            'due' => $this->status === 'written_off' ? '0.00' : $balance['due'],
            'written_off' => $this->when($this->status === 'written_off', $balance['due']),
            'status' => $this->shownStatus(),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'due_at' => $this->due_at?->toIso8601String(),
            'lines' => InvoiceLineResource::collection($this->lines),
        ];
    }
}
