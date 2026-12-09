<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\PlanVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One price of a plan: interval, price, dates (effective_to inclusive, null
 * open-ended), trial days, status and the features it sells; with the number
 * of running subscriptions for the platform (D75-4).
 *
 * @mixin PlanVersion
 */
class PlanVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version_no' => $this->version_no,
            'billing_interval' => $this->billing_interval,
            'price' => $this->price,
            'currency' => $this->currency,
            'effective_from' => $this->effective_from->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'trial_days' => $this->trial_days,
            'status' => $this->status,
            'is_active' => $this->is_active,
            'features' => PlanFeatureResource::collection($this->whenLoaded('features')),
            'running_subscriptions' => $this->when(
                array_key_exists('running_subscriptions_count', $this->getAttributes()),
                fn (): int => (int) $this->running_subscriptions_count,
            ),
        ];
    }
}
