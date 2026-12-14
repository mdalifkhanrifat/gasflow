<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\Building;
use Illuminate\Http\Request;

/**
 * A building with its place and billing, as the buildings page shows it.
 *
 * @mixin Building
 */
class BuildingProfileResource extends BuildingResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'address' => $this->address,
            'city' => $this->city,
            'district' => $this->district,
            'country_code' => $this->country_code,
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'billing_mode' => $this->billing_mode,
            'utility_account_reference' => $this->utility_account_reference,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
