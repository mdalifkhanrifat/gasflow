<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A SaaS package sold per building (design 01 §10): its versions carry the
 * price and the features, its templates the default features of a new
 * version. Plans follow draft -> active -> retired (V7.36); the code is fixed
 * and is the plan's key in URLs and the API. Drafts and templates are read
 * only with platform.catalogue.manage (V7.40).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property array<string, array<string, string>> $translations
 * @property string $status draft / active / retired (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 */
class SaasPlan extends Model
{
    use HasLifecycle, SoftDeletes;

    protected $table = 'saas_plans';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['translations' => 'array'];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /** @return HasMany<PlanVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    /** @return HasMany<PlanFeatureTemplate, $this> */
    public function templates(): HasMany
    {
        return $this->hasMany(PlanFeatureTemplate::class);
    }
}
