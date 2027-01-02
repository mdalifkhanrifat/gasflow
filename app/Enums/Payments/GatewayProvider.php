<?php

namespace App\Enums\Payments;

/**
 * The online payment providers a gateway can be set up for, and what an
 * account of each consists of. The value is its code in
 * integration_providers, where the platform can switch it off.
 */
enum GatewayProvider: string
{
    case SslCommerz = 'sslcommerz';
    case Bkash = 'bkash';

    /** @return list<string> the secrets of an account; its identifier is not one */
    public function secrets(): array
    {
        return match ($this) {
            self::SslCommerz => ['store_password'],
            self::Bkash => ['app_key', 'app_secret', 'username', 'password'],
        };
    }
}
