<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\FlatOccupancy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Who lived in or answered for a flat for a time, as the API shows it
 * (loaded withCustomer() and its openHandover: the meter billed to it now; the customer is null where another organization's
 * customer is not the reader's to see).
 *
 * @mixin FlatOccupancy
 */
class OccupancyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $handover = $this->openHandover;
        $meter = $handover?->placement?->meter;

        return [
            'id' => $this->id,
            'customer' => $this->customer_public_id === null ? null
                : ['public_id' => $this->customer_public_id, 'code' => $this->customer_code, 'name' => $this->customer_name],
            'occupancy_type' => $this->occupancy_type,
            'is_primary_contact' => $this->is_primary_contact,
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'status' => $this->status,
            'meter' => $meter === null ? null : [
                'id' => $meter->id, 'meter_number' => $meter->meter_number, 'status' => $meter->status,
                'billed_from' => $handover->valid_from->toDateString(), 'opening_reading' => $handover->opening_reading,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
