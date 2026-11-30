<?php

namespace App\Http\Resources\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member of the request's organization: who, in which status, since when.
 *
 * @mixin OrganizationMembership
 */
class MembershipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'joined_at' => $this->joined_at?->toIso8601String(),
            'invited_at' => $this->created_at?->toIso8601String(),
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('code')->sort()->values()->all(), []),
            'user' => [
                'id' => $this->user?->public_id,
                'name' => $this->user?->name,
                'email' => $this->user?->email,
            ],
        ];
    }
}
