<?php

/**
 * Links in emails (password reset, email verification) are built from the
 * request, so production refuses a request for any host but the app's own.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustHosts;

describe('trusted hosts', function () {
    it('are checked on every request', function () {
        // Act
        $registered = app(Kernel::class)->hasMiddleware(TrustHosts::class);

        // Assert
        expect($registered)->toBeTrue();
    });
});
