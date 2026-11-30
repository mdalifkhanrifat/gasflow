<?php

namespace App\Http\Resources\Tenancy;

use App\Models\Tenancy\BuildingMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where a member works: the building, the member, the building roles and
 * since (and until) when.
 *
 * @mixin BuildingMembership
 */
class BuildingMembershipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'valid_from' => $this->valid_from->toIso8601String(),
            'valid_to' => $this->valid_to?->toIso8601String(),
            'building' => ['id' => $this->building?->public_id, 'name' => $this->building?->name],
            'membership_id' => $this->organization_membership_id,
            'user' => [
                'id' => $this->membership?->user?->public_id,
                'name' => $this->membership?->user?->name,
                'email' => $this->membership?->user?->email,
            ],
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('code')->sort()->values()->all(), []),
        ];
    }
}
