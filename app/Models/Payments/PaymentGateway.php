<?php

namespace App\Models\Payments;

use App\Enums\Payments\GatewayProvider;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The account of an organization with an online payment provider. Its secrets
 * are encrypted with the application key and never leave the server.
 *
 * @property int $id
 * @property int $organization_id
 * @property GatewayProvider $provider
 * @property string $environment sandbox / production
 * @property string|null $merchant_identifier the store or wallet the money goes to
 * @property array<string, string> $credentials_encrypted the secrets, readable here
 * @property string $status inactive / active / disabled (status_definitions)
 * @property Carbon $updated_at
 */
#[Table('organization_payment_gateways')]
#[Hidden(['credentials_encrypted', 'webhook_secret_encrypted'])]
class PaymentGateway extends Model
{
    use HasLifecycle, SoftDeletes;

    public const string SANDBOX = 'sandbox';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['provider' => GatewayProvider::class, 'credentials_encrypted' => 'encrypted:array'];
    }

    /** The one of an organization with a provider, in the sandbox. */
    public static function accountOf(int $organizationId, GatewayProvider $provider): ?self
    {
        return self::query()->where(['organization_id' => $organizationId, 'provider' => $provider->value, 'environment' => self::SANDBOX])->first();
    }
}
