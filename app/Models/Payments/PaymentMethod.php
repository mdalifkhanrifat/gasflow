<?php

namespace App\Models\Payments;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A way to pay (payment_method_catalog, design 01): wallet, gateway, bank,
 * cash or other. SaaS payments and, later, customer payments name one by
 * its code.
 *
 * @property string $code
 * @property string $name
 * @property string $method_type wallet / gateway / bank / cash / other
 * @property array<string, array<string, string>> $translations
 * @property bool $is_active
 */
class PaymentMethod extends Model
{
    use HasLifecycle, HasTranslations, SoftDeletes;

    public $incrementing = false;

    protected $table = 'payment_method_catalog';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['translations' => 'array'];
    }

    /**
     * The methods a new payment may use, by type, then name.
     *
     * @return Builder<self>
     */
    public static function usable(): Builder
    {
        return self::query()->active()->orderBy('method_type')->orderBy('name');
    }
}
