<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\InvoiceLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A line of an invoice, written or only previewed.
 *
 * @mixin InvoiceLine
 */
class InvoiceLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return self::shown($this->resource->getAttributes());
    }

    /**
     * @param  array<string, mixed>  $line  the columns of invoice_lines
     * @return array<string, mixed>
     */
    public static function shown(array $line): array
    {
        return [
            'type' => $line['line_type'],
            'description' => $line['description'],
            'from' => $line['segment_from'],
            'to' => $line['segment_to'],
            'split_method' => $line['split_method'],
            'quantity' => $line['quantity'],
            'unit' => $line['unit'],
            'rate' => $line['unit_rate'],
            'total' => $line['line_total'],
        ];
    }
}
