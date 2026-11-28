<?php

namespace App\Providers;

use App\Services\Identity\RowLevelSecurityUserProvider;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

/**
 * Authentication with Laravel Fortify (D58). Users are read and written
 * through the row-level security user provider ("rls", D59). The routes stay
 * off until the sign-in endpoint and its rate limit are in place.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();
    }

    public function boot(): void
    {
        Auth::provider('rls', fn (Application $app, array $config) => new RowLevelSecurityUserProvider(
            $app->make('hash'),
            $config['model'],
            $app->make(DatabaseContext::class),
            $app->make(ConnectionInterface::class),
        ));
    }
}
