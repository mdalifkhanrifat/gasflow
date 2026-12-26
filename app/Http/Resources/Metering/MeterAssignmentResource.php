<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\MeterAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where a meter sat for a time, as the API shows it (loaded with its flat;
 * null for a meter of the building itself).
 *
 * @mixin MeterAssignment
 */
class MeterAssignmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'flat' => $this->flat === null ? null : ['id' => $this->flat->id, 'code' => $this->flat->code],
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'opening_reading' => $this->opening_reading,
            'closing_reading' => $this->closing_reading,
            'note' => $this->note,
        ];
    }
}
