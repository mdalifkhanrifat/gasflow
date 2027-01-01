<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * What a back-dated rate changes on one issued bill (PriceDifferences).
 *
 * @property stdClass $resource
 */
class PriceDifferenceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            // Null while nobody has decided; the line is what is settled.
            'id' => $row->id,
            'line_id' => $row->invoice_line_id,
            'status' => $row->status,
            'outcome' => $row->outcome,
            'invoice' => ['id' => $row->public_id, 'invoice_no' => $row->invoice_no, 'customer' => $row->customer_name_snapshot, 'flat' => $row->flat_code_snapshot],
            'starts_on' => $row->segment_from,
            'ends_on' => $row->segment_to,
            'quantity' => $row->quantity,
            'unit' => $row->unit,
            'billed_rate' => $row->billed_rate,
            'new_rate' => $row->new_rate,
            'billed' => $row->billed_amount,
            'recalculated' => $row->recalculated_amount,
            'charges' => $row->charge_difference,
            'amount' => $row->amount,
            'due' => $row->due,
            'currency' => $row->currency,
            'on_invoice' => $row->on_invoice,
        ];
    }
}
