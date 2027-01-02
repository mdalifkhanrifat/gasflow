<?php

namespace App\Actions\Payments;

use App\Enums\Payments\GatewayProvider;
use App\Models\Organizations\Organization;
use App\Models\Payments\PaymentGateway;
use Illuminate\Support\Facades\DB;

/**
 * Saves the account of an organization with a payment provider
 * (payment_gateway.manage, checked by the request and the database). Secrets
 * that are not given stay as they are.
 */
final class SetUpGateway
{
    /**
     * @param  array{identifier: string, active: bool, secrets?: array<string, string>|null}  $account
     */
    public function handle(Organization $organization, GatewayProvider $provider, #[\SensitiveParameter] array $account): PaymentGateway
    {
        return DB::transaction(function () use ($organization, $provider, $account): PaymentGateway {
            // One at a time: the first save makes the row.
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $gateway = PaymentGateway::accountOf($organization->id, $provider) ?? (new PaymentGateway)->forceFill([
                'organization_id' => $organization->id, 'provider' => $provider, 'environment' => PaymentGateway::SANDBOX, 'credentials_encrypted' => [],
            ]);
            $gateway->forceFill([
                'merchant_identifier' => $account['identifier'],
                'credentials_encrypted' => [...$gateway->credentials_encrypted, ...array_filter($account['secrets'] ?? [], fn (?string $secret): bool => filled($secret))],
                'status' => $account['active'] ? 'active' : 'inactive',
            ])->save();

            return $gateway->refresh();
        });
    }
}
