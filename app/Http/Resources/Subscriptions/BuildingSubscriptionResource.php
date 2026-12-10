<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\BuildingSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A building's subscription with its dates, building, plan and version; the
 * owner organization only in the platform's listing. Times in ISO 8601,
 * null when the status has none (V7.40).
 *
 * @mixin BuildingSubscription
 */
class BuildingSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $version = $this->planVersion;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'is_running' => $this->is_active,
            'starts_at' => $this->starts_at->toIso8601String(),
            'trial_ends_at' => $this->trial_ends_at?->toIso8601String(),
            'current_period_start' => $this->current_period_start?->toIso8601String(),
            'current_period_end' => $this->current_period_end?->toIso8601String(),
            'grace_ends_at' => $this->grace_ends_at?->toIso8601String(),
            'cancel_at_period_end' => $this->cancel_at_period_end,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'building' => [
                'id' => $this->building_public_id,
                'code' => $this->building_code,
                'name' => $this->building_name,
                'city' => $this->building_city,
                'is_deleted' => $this->building_is_deleted,
            ],
            'organization' => $this->when(
                array_key_exists('organization_public_id', $this->getAttributes()),
                fn (): array => ['id' => $this->organization_public_id, 'code' => $this->organization_code, 'name' => $this->organization_name],
            ),
            'plan' => [
                'code' => $version->plan->code,
                'name' => $version->plan->translated('name'),
            ],
            'version' => [
                'id' => $version->id,
                'version_no' => $version->version_no,
                'billing_interval' => $version->billing_interval,
                'price' => $version->price,
                'currency' => $version->currency,
                'trial_days' => $version->trial_days,
            ],
        ];
    }
}
