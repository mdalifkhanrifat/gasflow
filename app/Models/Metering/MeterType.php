<?php

namespace App\Models\Metering;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A kind of meter (meter_type_catalog, design 01): a meter names one by its
 * code. A platform catalogue without tenant data, written only with
 * platform.catalogue.manage; the code never changes (V7.36). Types switch
 * on and off; a switched-off type keeps its meters.
 *
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property array<string, array<string, string>> $translations
 * @property string $status active / inactive (generic status set)
 * @property bool $is_active
 */
class MeterType extends Model
{
    use HasLifecycle, HasTranslations, SoftDeletes;

    /**
     * Types the database names in code (reconciliation's main meter, the
     * metered charges): never switched off or deleted (V7.53, migration
     * 000161 retains the same codes).
     */
    public const array RETAINED = ['main'];

    public $incrementing = false;

    protected $table = 'meter_type_catalog';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['translations' => 'array'];
    }

    /**
     * The catalogue as a reader sees it: the active types, and for a
     * catalogue manager the switched-off ones too; by name.
     *
     * @return Builder<self>
     */
    public static function catalogue(bool $managesCatalogue): Builder
    {
        $query = $managesCatalogue ? self::query()->live() : self::query()->active();

        return $query->orderBy('name');
    }

    /**
     * One type of the catalogue by its code.
     *
     * @throws ModelNotFoundException<self> for an unknown or deleted type
     */
    public static function findLive(string $code): self
    {
        return self::query()->live()->whereKey($code)->firstOrFail();
    }

    public function isRetained(): bool
    {
        return in_array($this->code, self::RETAINED, true);
    }
}
