<?php

namespace App\Actions\Identity;

use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * Fortify's "make a secret" step. Asked to make a new secret (force) for a
 * user who already confirmed one, Fortify keeps the old confirmation, so the
 * next sign-in would ask for a code of a secret the user never scanned. The
 * new secret waits for its own first code instead (D63).
 */
final class StartTwoFactorEnrolment extends EnableTwoFactorAuthentication
{
    public function __invoke($user, $force = false)
    {
        parent::__invoke($user, $force);

        if ($force === true && $user->two_factor_confirmed_at !== null) {
            $user->forceFill(['two_factor_confirmed_at' => null])->save();
        }
    }
}
