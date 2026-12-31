<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\MeterAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Date;

/**
 * A meter to read in a period, with its reading there (loaded
 * withReadingOf()) and what it is compared with (withLastReading()). A meter removed or replaced since takes no reading any
 * more and stays missing.
 *
 * @mixin MeterAssignment
 */
class ReadingPeriodMeterResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'placement_id' => $this->id,
            'meter' => ['id' => $this->meter_id, 'meter_number' => $this->meter_number, 'meter_type' => $this->meter_type, 'status' => $this->meter_status],
            'flat' => $this->flat_id === null ? null : ['id' => $this->flat_id, 'code' => $this->flat_code],
            'state' => $this->reading_state,
            'last_reading' => $this->last_reading,
            'rollover_max' => $this->rollover_max,
            'reading' => $this->reading_id === null ? null : [
                'id' => $this->reading_id,
                'status' => $this->reading_status,
                'previous_reading' => $this->previous_reading,
                'current_reading' => $this->current_reading,
                'consumption' => $this->consumption,
                'taken_at' => Date::parse($this->reading_taken_at)->toIso8601String(),
                'has_photo' => $this->reading_has_photo,
            ],
        ];
    }
}
