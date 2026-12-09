<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\Subscriptions\FeatureCatalogEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A feature a plan can sell, described in every supported language; a
 * limitable feature takes a limit in a plan version.
 *
 * @mixin FeatureCatalogEntry
 */
class FeatureResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->feature_code,
            'module' => $this->module_code,
            'description' => $this->translated('description'),
            'is_limitable' => $this->is_limitable,
            'status' => $this->status,
            'is_active' => $this->is_active,
        ];
    }
}
