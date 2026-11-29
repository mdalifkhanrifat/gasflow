<?php

namespace App\Http\Resources\Organizations;

use App\Models\Organizations\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An organization as the API shows it: known by its public id.
 *
 * @mixin Organization
 */
class OrganizationResource extends JsonResource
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
        ];
    }
}
