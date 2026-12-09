<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\PlanFeatureTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan's default feature, copied into a new version.
 *
 * @mixin PlanFeatureTemplate
 */
class PlanFeatureTemplateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'feature' => $this->feature_code,
            'enabled' => $this->enabled,
        ];
    }
}
