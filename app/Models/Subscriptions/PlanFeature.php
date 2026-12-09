<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A feature a plan version sells, with its limit where the feature has one
 * (design 01 §10). Written only while the version is a draft (V7.36); never
 * deleted (history).
 *
 * @property int $id
 * @property int $plan_version_id
 * @property string $feature_code
 * @property bool $enabled
 * @property int|null $limit_value
 * @property array<string, mixed> $configuration
 * @property string $status
 * @property bool $is_active
 * @property bool $is_deleted
 */
class PlanFeature extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'limit_value' => 'integer',
            'configuration' => 'array',
        ];
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'plan_version_id');
    }
}
