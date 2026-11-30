<?php

namespace App\Http\Resources\Organizations;

use App\Models\Organizations\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An organization with its profile, for the Organizations page.
 *
 * @mixin Organization
 */
class OrganizationProfileResource extends JsonResource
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
            'legal_name' => $this->legal_name,
            'registration_no' => $this->registration_no,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'default_locale' => $this->default_locale,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
