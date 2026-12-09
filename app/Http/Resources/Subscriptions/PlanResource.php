<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\SaasPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A SaaS plan with its name and description in every supported language,
 * its versions and, for a catalogue manager, its default feature templates.
 * With subscriber counts (platform only) the plan also gives their sum.
 *
 * @mixin SaasPlan
 */
class PlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->translated('name'),
            'description' => $this->translated('description'),
            'status' => $this->status,
            'is_active' => $this->is_active,
            'versions' => PlanVersionResource::collection($this->whenLoaded('versions')),
            'templates' => PlanFeatureTemplateResource::collection($this->whenLoaded('templates')),
            'running_subscriptions' => $this->when(
                array_key_exists('running_subscriptions_count', $this->getAttributes()),
                fn (): int => (int) $this->running_subscriptions_count,
            ),
        ];
    }
}
