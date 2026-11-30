<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A building as the API shows it: known by its public id, and whether the
 * request's organization owns it (or works in it under a grant).
 *
 * @mixin Building
 */
class BuildingResource extends JsonResource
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
            'status' => $this->status,
            'owned' => $this->tenant_organization_id === app(TenantContext::class)->organization()?->id,
        ];
    }
}
