<?php

namespace App\Http\Resources\Tenancy;

use App\Models\Tenancy\BuildingAccessGrant;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A grant as its owner or grantee sees it: given or received, the building
 * (hidden from a grantee once the grant no longer runs) and the other side,
 * named by access_grant_partner() (D67).
 *
 * @mixin BuildingAccessGrant
 */
class AccessGrantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $organization = app(TenantContext::class)->organization();

        return [
            'id' => $this->id,
            'direction' => $this->building_owner_organization_id === $organization?->id ? 'given' : 'received',
            'building' => $this->building === null ? null : [
                'id' => $this->building->public_id,
                'name' => $this->building->name,
            ],
            'partner' => [
                'id' => $this->getAttribute('partner_public_id'),
                'name' => $this->getAttribute('partner_name'),
            ],
            'access_role' => $this->access_role,
            'valid_from' => $this->valid_from->toDateString(),
            'valid_to' => $this->valid_to?->toDateString(),
            'status' => $this->status,
            'granted_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
