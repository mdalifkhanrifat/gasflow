<?php

namespace App\Http\Resources\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An open invitation as its link shows it (D64-1): which organization, for
 * which email, and whether the invitee chooses a password (a new user) or
 * signs in first (an existing one).
 *
 * @mixin OrganizationMembership
 */
class InvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'organization' => [
                'id' => $this->organization?->public_id,
                'name' => $this->organization?->name,
            ],
            'email' => $this->user?->email,
            'name' => $this->user?->name,
            'new_user' => $this->user?->status === 'invited',
            'signed_in_as_invitee' => $request->user()?->id === $this->user_id,
        ];
    }
}
