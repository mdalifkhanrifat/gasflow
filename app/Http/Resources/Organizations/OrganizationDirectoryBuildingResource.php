<?php

namespace App\Http\Resources\Organizations;

use App\Models\Organizations\OrganizationDirectoryBuilding;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A building of one organization in the platform's organization directory,
 * with its running subscription and plan, or a null subscription.
 *
 * @mixin OrganizationDirectoryBuilding
 */
class OrganizationDirectoryBuildingResource extends JsonResource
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
            'city' => $this->city,
            'status' => $this->status,
            'created_at' => $this->created_at->toIso8601String(),
            'subscription' => $this->subscription_status === null ? null : [
                'status' => $this->subscription_status,
                'plan' => ['code' => $this->plan_code, 'name' => $this->plan_name, 'version_no' => $this->plan_version_no],
                'billing_interval' => $this->billing_interval,
                'starts_at' => $this->subscription_starts_at?->toIso8601String(),
                'current_period_end' => $this->subscription_period_end?->toIso8601String(),
            ],
        ];
    }
}
