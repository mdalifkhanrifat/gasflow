<?php

namespace App\Actions\Identity;

use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Contracts\Auth\StatefulGuard;
use Laravel\Fortify\Actions\CompletePasswordReset;

/**
 * Fortify's last step of a password reset (a new remember token, so every
 * remember-me cookie stops working, and the PasswordReset event), written as
 * the user like the new password itself (ResetUserPassword).
 */
final class FinishPasswordReset extends CompletePasswordReset
{
    public function __construct(private readonly DatabaseContext $context) {}

    /**
     * @param  StatefulGuard  $guard
     * @param  mixed  $user
     */
    public function __invoke($guard, $user): void
    {
        $this->context->temporarily(['user_id' => $user->id], fn () => parent::__invoke($guard, $user));
    }
}
