<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\BuildingOwnership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An owner of a building for a time, as the API shows it.
 *
 * @mixin BuildingOwnership
 */
class OwnershipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'owner_name' => $this->owner_name,
            'contact_phone' => $this->contact_phone,
            'ownership_share' => $this->ownership_share,
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
