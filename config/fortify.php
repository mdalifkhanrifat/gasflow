<?php

use Laravel\Fortify\Features;

/*
 * Fortify is the headless authentication backend of the Vue app (D58). It
 * renders no views: the routes answer JSON under /api/v1/auth, the paths nginx
 * sends to Laravel. GasFlow has no public sign-up, because administrators
 * create organizations and users. Each feature is switched on in the commit
 * that builds and tests it.
 */
return [

    'guard' => 'web',

    'middleware' => ['web', 'throttle:auth'],

    'auth_middleware' => 'auth',

    'passwords' => 'users',

    'username' => 'email',

    'email' => 'email',

    'lowercase_usernames' => true,

    'views' => false,

    'home' => '/',

    'prefix' => 'api/v1/auth',

    'domain' => null,

    'limiters' => [
        'login' => null,
        'two-factor' => 'two-factor',
        'passkeys' => null,
    ],

    'paths' => [],

    'redirects' => [],

    'features' => [
        Features::resetPasswords(),
        Features::updatePasswords(),
        Features::emailVerification(),
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],

];
