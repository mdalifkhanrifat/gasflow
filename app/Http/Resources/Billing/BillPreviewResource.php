<?php

namespace App\Http\Resources\Billing;

use App\Services\Billing\Bill;
use App\Services\Billing\MonthlyBills;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a month would bill now, or what stands in its way (blocker), and the
 * meters that get no bill, each with its reason (MonthlyBills).
 *
 * @mixin MonthlyBills
 */
class BillPreviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'blocker' => $this->blocker,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'due_on' => $this->dueOn,
            'total' => $this->total,
            'bills' => array_map(fn (Bill $bill): array => [
                'flat' => $bill->invoice['flat_code_snapshot'],
                'customer' => $bill->invoice['customer_name_snapshot'],
                'meter_number' => $bill->invoice['meter_number_snapshot'],
                'unit' => $bill->invoice['unit_snapshot'],
                'previous_reading' => $bill->invoice['previous_reading'],
                'current_reading' => $bill->invoice['current_reading'],
                'consumption' => $bill->invoice['consumption'],
                'total' => $bill->invoice['total'],
                'lines' => array_map(InvoiceLineResource::shown(...), $bill->lines),
            ], $this->bills),
            'unbilled' => $this->unbilled,
        ];
    }
}
