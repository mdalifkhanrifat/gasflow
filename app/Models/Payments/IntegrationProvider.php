<?php

namespace App\Models\Payments;

use App\Enums\Payments\GatewayProvider;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * A service outside GasFlow (integration_providers), in the platform's
 * catalogue.
 *
 * @property string $code
 * @property string $provider_type payment / sms / ...
 * @property string $display_name
 */
class IntegrationProvider extends Model
{
    use HasLifecycle;

    /**
     * The active payment providers GasFlow can work with, SSLCommerz first
     * (owner, 2027-01-02).
     *
     * @return Collection<int, self>
     */
    public static function forPayments(): Collection
    {
        $known = array_column(GatewayProvider::cases(), 'value');

        return self::query()->active()->where('provider_type', 'payment')->whereIn('code', $known)->get()
            ->sortBy(fn (self $provider): int|false => array_search($provider->code, $known, true))->values();
    }

    public function gateway(): GatewayProvider
    {
        return GatewayProvider::from($this->code);
    }
}
