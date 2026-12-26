<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\MeterEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What happened to a meter, as the API shows it.
 *
 * @mixin MeterEvent
 */
class MeterEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_type' => $this->event_type,
            'event_at' => $this->event_at->toIso8601String(),
            'reading' => $this->reading_at_event,
            'reason' => $this->reason,
        ];
    }
}
