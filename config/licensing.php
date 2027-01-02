<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted license signing keys (design 09 §3)
    |--------------------------------------------------------------------------
    |
    | key_id => base64 Ed25519 public key, read from a file that is part of the
    | build. It is deliberately not configurable through the environment: whoever
    | could choose the trusted keys could sign their own license. Release images
    | replace this file with the production keys only, so the development key is
    | never trusted there. Private keys are never stored in the repository; the
    | owner keeps them, sealed with a passphrase (php artisan license:keygen).
    |
    */

    'public_keys_file' => resource_path('licensing/public-keys.json'),

    'public_keys' => json_decode(
        (string) file_get_contents(resource_path('licensing/public-keys.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    ),

    /*
    | Where this installation's license lives (git-ignored). The owner issues it
    | with php artisan license:issue; nobody can run the app without one.
    */

    'license_file' => storage_path('app/license/license.json'),

    /*
    | Route names that may still write while the license is locked (design 09
    | §3: read-only mode). Everything else that is not GET/HEAD/OPTIONS gets 423.
    | Signing in and out (with the two-factor challenge), getting back into an
    | account (reset link, new password, verification email) and setting up
    | two-factor (password confirmation, enrolment) are here, and installing a
    | new license.
    */

    'locked_write_routes' => [
        'login.store', 'two-factor.login.store', 'logout', 'password.email', 'password.update', 'verification.send',
        'password.confirm.store', 'two-factor.enable', 'two-factor.confirm', 'api.platform.license.update',
    ],

];
