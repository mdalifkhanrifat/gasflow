<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An area of a building's setup (setup_area_catalog, design V7.4): meter
 * topology, pipeline, riser and valves … A setup task names one by its code.
 *
 * @property string $code
 * @property string $name
 * @property int $sort_order
 * @property array<string, array<string, string>> $translations
 * @property bool $is_active
 */
class SetupArea extends Model
{
    use HasLifecycle, HasTranslations, SoftDeletes;

    public $incrementing = false;

    protected $table = 'setup_area_catalog';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['translations' => 'array'];
    }

    /**
     * The areas a task may name, in catalogue order.
     *
     * @return Builder<self>
     */
    public static function usable(): Builder
    {
        return self::query()->active()->orderBy('sort_order')->orderBy('code');
    }
}
