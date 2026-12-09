<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A plan's default feature: switched on or off, copied into a new version
 * (design 01 §10). One row per plan and feature, keyed by both; frozen once
 * the plan is retired (V7.40).
 *
 * @property int $saas_plan_id
 * @property string $feature_code
 * @property bool $enabled
 * @property array<string, mixed> $configuration
 * @property string $status
 * @property bool $is_active
 * @property bool $is_deleted
 */
class PlanFeatureTemplate extends Model
{
    use HasLifecycle, SoftDeletes;

    public $incrementing = false;

    protected $primaryKey = 'feature_code';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'configuration' => 'array',
        ];
    }

    /**
     * The row is keyed by its plan and its feature together.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        return $query->where('saas_plan_id', $this->getOriginal('saas_plan_id') ?? $this->saas_plan_id)
            ->where('feature_code', $this->getOriginal('feature_code') ?? $this->feature_code);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query): Builder
    {
        return $this->setKeysForSaveQuery($query);
    }
}
