<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\InvoiceLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A line of an invoice, written or only previewed. One that bills what a
 * back-dated rate changed also names the bill it corrects, an installment its
 * agreement and number. Gas names the companies it came from, each since its
 * first day on the line, where a supply change told (V7.86).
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
        $corrects = $line['line_type'] === 'retro_adjustment' ? json_decode((string) $line['calculation_snapshot'], true) : null;
        $part = $line['line_type'] === 'installation_emi' ? json_decode((string) $line['calculation_snapshot'], true) : null;

        $gas = $line['line_type'] === 'gas_charge' ? json_decode((string) $line['calculation_snapshot'], true) : null;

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
            ...(is_array($gas) && isset($gas['suppliers']) ? ['suppliers' => $gas['suppliers']] : []),
            ...(is_array($corrects) ? ['corrects' => ['invoice_no' => $corrects['invoice_no'], 'starts_on' => $corrects['from'], 'ends_on' => $corrects['to']]] : []),
            ...(is_array($part) && isset($part['installment_id']) ? ['installment' => ['agreement_no' => $part['agreement_no'], 'no' => $part['installment_no'], 'of' => $part['installment_count'], 'due_on' => $part['due_on']]] : []),
        ];
    }
}
