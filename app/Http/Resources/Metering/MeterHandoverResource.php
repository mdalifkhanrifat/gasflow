<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\MeterHandover;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Whom a meter was billed to for a time, as the API shows it (loaded
 * withOccupant(); the customer is null where another organization's customer
 * is not the reader's to see).
 *
 * @mixin MeterHandover
 */
class MeterHandoverResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $occupancy = $this->occupancy;

        return [
            'id' => $this->id,
            'placement_id' => $this->meter_assignment_id,
            'occupancy' => $occupancy === null ? null : [
                'id' => $occupancy->id,
                'occupancy_type' => $occupancy->occupancy_type,
                'customer' => $occupancy->customer_public_id === null ? null
                    : ['public_id' => $occupancy->customer_public_id, 'code' => $occupancy->customer_code, 'name' => $occupancy->customer_name],
            ],
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'opening_reading' => $this->opening_reading,
            'closing_reading' => $this->closing_reading,
            'note' => $this->handover_note,
            'status' => $this->status,
        ];
    }
}
