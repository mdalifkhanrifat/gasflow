<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\BuildingVendorAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A gas vendor of a building for a time, as the API shows it (loaded
 * withVendor()).
 *
 * @mixin BuildingVendorAssignment
 */
class VendorAssignmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vendor' => ['public_id' => $this->vendor_public_id, 'name' => $this->vendor_name],
            'agreement_reference' => $this->agreement_reference,
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
