<?php

namespace App\Http\Resources\Organizations;

use App\Models\Organizations\OrganizationDirectoryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An organization in the platform's organization directory: who it is, its
 * status, and how many working members and owned buildings it has.
 *
 * @mixin OrganizationDirectoryEntry
 */
class OrganizationDirectoryEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'code' => $this->code,
            'name' => $this->name,
            'organization_type' => $this->organization_type,
            'status' => $this->status,
            'member_count' => $this->member_count,
            'building_count' => $this->building_count,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
