<?php

namespace App\Actions\Identity;

use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Fortify;
use SensitiveParameter;

/**
 * A recovery code that let the user in is used up (D63): it is removed from
 * the user's codes, not replaced by a new one, so the remaining count is
 * true. Written as the user, because the challenge runs before anyone is
 * signed in and row-level security would otherwise change no row (M3).
 */
final class UseRecoveryCode
{
    public function __construct(private readonly DatabaseContext $context) {}

    public function handle(User $user, #[SensitiveParameter] string $code): void
    {
        $remaining = array_values(array_filter(
            $user->recoveryCodes(),
            fn (mixed $kept): bool => ! is_string($kept) || ! hash_equals($kept, $code),
        ));

        $this->context->temporarily(['user_id' => $user->id], fn () => $user->forceFill([
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($remaining, JSON_THROW_ON_ERROR)),
        ])->save());

        RecoveryCodeReplaced::dispatch($user, $code);
    }
}
