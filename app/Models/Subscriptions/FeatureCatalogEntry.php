<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Model;

/**
 * A feature a plan can sell (design 01 §10): its code and module are fixed,
 * only its names and whether it is on change (V7.36). Limitable features
 * take a limit in a plan version.
 *
 * @property string $feature_code
 * @property string $module_code
 * @property string $description
 * @property bool $is_limitable
 * @property array<string, array<string, string>> $translations
 * @property string $status
 * @property bool $is_active
 * @property bool $is_deleted
 */
class FeatureCatalogEntry extends Model
{
    use HasLifecycle, HasTranslations;

    public $incrementing = false;

    protected $table = 'feature_catalog';

    protected $primaryKey = 'feature_code';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_limitable' => 'boolean',
            'translations' => 'array',
        ];
    }
}
