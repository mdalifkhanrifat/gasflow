<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\Flat;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A flat as the API shows it, inside its building.
 *
 * @mixin Flat
 */
class FlatResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'floor_label' => $this->floor_label,
            'area_sqft' => $this->area_sqft,
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
