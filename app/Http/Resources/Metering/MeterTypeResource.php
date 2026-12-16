<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\MeterType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A meter type with its name and description in every language; a
 * retained type is never switched off.
 *
 * @mixin MeterType
 */
class MeterTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->translated('name'),
            'description' => $this->translated('description'),
            'status' => $this->status,
            'is_active' => $this->is_active,
            'is_retained' => $this->isRetained(),
        ];
    }
}
