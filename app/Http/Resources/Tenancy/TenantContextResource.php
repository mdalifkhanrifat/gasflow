<?php

namespace App\Http\Resources\Tenancy;

use App\Http\Resources\Buildings\BuildingResource;
use App\Http\Resources\Organizations\OrganizationResource;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The organization and building the request works in (null when none).
 *
 * @property TenantContext $resource
 */
class TenantContextResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $organization = $this->resource->organization();
        $building = $this->resource->building();

        return [
            'organization' => $organization === null ? null : new OrganizationResource($organization),
            'building' => $building === null ? null : new BuildingResource($building),
        ];
    }
}
