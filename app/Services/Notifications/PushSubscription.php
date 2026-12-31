<?php

namespace App\Services\Notifications;

use SensitiveParameter;

/**
 * Where a browser receives messages, and its keys to encrypt them with.
 * Kept encrypted in user_devices.push_token_encrypted: whoever has it can
 * send to that phone.
 */
final readonly class PushSubscription
{
    public function __construct(
        #[SensitiveParameter] public string $endpoint,
        #[SensitiveParameter] public string $publicKey,
        #[SensitiveParameter] public string $authToken,
    ) {}

    public static function fromToken(#[SensitiveParameter] string $token): ?self
    {
        $value = json_decode($token, true);

        return is_array($value) && is_string($value['endpoint'] ?? null) && is_string($value['p256dh'] ?? null) && is_string($value['auth'] ?? null)
            ? new self($value['endpoint'], $value['p256dh'], $value['auth'])
            : null;
    }

    public function toToken(): string
    {
        return json_encode(['endpoint' => $this->endpoint, 'p256dh' => $this->publicKey, 'auth' => $this->authToken], JSON_THROW_ON_ERROR);
    }
}
