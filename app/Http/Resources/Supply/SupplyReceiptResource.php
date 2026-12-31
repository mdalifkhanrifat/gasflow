<?php

namespace App\Http\Resources\Supply;

use App\Models\Buildings\Building;
use App\Models\Supply\GasSupplyReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * A gas supply receipt as the API shows it, inside its building. What was
 * paid is null for those who only read receipts (owner, 2026-12-31).
 *
 * @mixin GasSupplyReceipt
 */
class SupplyReceiptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $showsCosts = Gate::allows('viewSupplyCosts', (new Building)->forceFill(['id' => $this->building_id]));
        $recorder = $this->recorder;

        return [
            'id' => $this->id,
            'supply_no' => $this->supply_no,
            'supplier_name' => $this->upstream_supplier_name,
            'supplier_reference' => $this->supplier_reference,
            'supply_date' => $this->supply_date->toDateString(),
            'quantity' => $this->quantity,
            'measurement_unit' => $this->measurement_unit,
            'unit_cost' => $showsCosts ? $this->unit_cost : null,
            'total_cost' => $showsCosts ? $this->total_cost : null,
            'currency' => $this->currency,
            'notes' => $this->notes,
            'status' => $this->status,
            'recorded_by' => $recorder === null ? null : ['id' => $recorder->public_id, 'name' => $recorder->name],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
