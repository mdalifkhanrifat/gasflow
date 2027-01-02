<?php

namespace App\Http\Resources\Organizations;

use App\Models\Organizations\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Settings page: the organization's defaults (null outside one) and the
 * security rules that apply to everyone.
 *
 * @property Organization|null $resource
 */
class OrganizationSettingsResource extends JsonResource
{
    /**
     * @param  list<string>  $mfaRoles  codes of the roles that must use two-step sign-in
     */
    public function __construct(
        ?Organization $organization,
        private readonly int $idleSessionMinutes,
        private readonly array $mfaRoles,
    ) {
        parent::__construct($organization);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'organization' => $this->resource === null ? null : [
                'id' => $this->resource->public_id,
                'name' => $this->resource->name,
                'default_locale' => $this->resource->default_locale,
                'location_tracking_policy' => $this->resource->location_tracking_policy,
                'customer_messages' => $this->resource->customer_messages,
            ],
            'security' => [
                'idle_session_minutes' => $this->idleSessionMinutes,
                'mfa_roles' => $this->mfaRoles,
            ],
        ];
    }
}
