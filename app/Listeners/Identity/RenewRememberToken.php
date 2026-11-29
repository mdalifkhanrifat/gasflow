<?php

namespace App\Listeners\Identity;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

/**
 * Turning two-factor on or off renews the user's remember-me token (D63):
 * a remember cookie from before would otherwise keep signing in without the
 * challenge. Written through the guard's provider, as the user.
 */
final class RenewRememberToken
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function handle(TwoFactorAuthenticationConfirmed|TwoFactorAuthenticationDisabled $event): void
    {
        $this->auth->guard()->getProvider()->updateRememberToken($event->user, Str::random(60));
    }
}
