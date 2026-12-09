<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\PlanFeature;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A feature a plan version sells, with its limit (null: no limit).
 *
 * @mixin PlanFeature
 */
class PlanFeatureResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'feature' => $this->feature_code,
            'enabled' => $this->enabled,
            'limit' => $this->limit_value,
        ];
    }
}
