<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\Meter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A meter as the API shows it, inside its building, with where it sits now
 * (loaded withPlacement(); placement.flat is null for a meter of the
 * building itself).
 *
 * @mixin Meter
 */
class MeterResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'meter_number' => $this->meter_number,
            'serial_number' => $this->serial_number,
            'meter_type' => $this->meter_type,
            'measurement_unit' => $this->measurement_unit,
            'meter_factor' => $this->meter_factor,
            'initial_reading' => $this->initial_reading,
            'rollover_max' => $this->rollover_max,
            'installed_at' => $this->installed_at?->toDateString(),
            'status' => $this->status,
            'placement' => $this->placement_id === null ? null : [
                'id' => $this->placement_id,
                'valid_from' => $this->placement_from,
                'flat' => $this->placement_flat_id === null ? null : ['id' => $this->placement_flat_id, 'code' => $this->placement_flat_code],
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
