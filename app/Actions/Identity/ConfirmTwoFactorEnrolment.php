<?php

namespace App\Actions\Identity;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use SensitiveParameter;

/**
 * Fortify's enrolment confirmation (the first code from the authenticator
 * app), limited like the sign-in challenge (D63): after five wrong codes in
 * a minute the user waits; a right code clears the count.
 */
final class ConfirmTwoFactorEnrolment extends ConfirmTwoFactorAuthentication
{
    public const int MAX_WRONG_CODES = 5;

    public function __invoke($user, #[SensitiveParameter] $code)
    {
        $key = 'two-factor-confirm:'.$user->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, self::MAX_WRONG_CODES)) {
            throw ValidationException::withMessages([
                'code' => [trans('auth.throttle', ['seconds' => RateLimiter::availableIn($key)])],
            ])->status(429);
        }

        try {
            parent::__invoke($user, $code);
        } catch (ValidationException $exception) {
            RateLimiter::hit($key);

            throw $exception;
        }

        RateLimiter::clear($key);
    }
}
