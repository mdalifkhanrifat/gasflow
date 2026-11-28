<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Identity\RowLevelSecurityUserProvider;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

/**
 * Authentication with Laravel Fortify (D58): JSON routes under /api/v1/auth for
 * the Vue app, no views and no sign-up. Users are read and written through the
 * row-level security user provider ("rls", D59). Fortify's own login limiter
 * stops an email from one address after five failed attempts.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Auth::provider('rls', fn (Application $app, array $config) => new RowLevelSecurityUserProvider(
            $app->make('hash'),
            $config['model'],
            $app->make(DatabaseContext::class),
            $app->make(ConnectionInterface::class),
        ));

        Fortify::authenticateUsing($this->authenticate(...));
    }

    /**
     * Only an active user with the right password signs in. Every refusal
     * (unknown email, wrong password, invited, suspended or closed account)
     * gets the same answer, so the form does not reveal which accounts exist.
     */
    private function authenticate(Request $request): ?User
    {
        $provider = Auth::getProvider();
        $credentials = [
            'email' => $request->string(Fortify::username())->value(),
            'password' => $request->string('password')->value(),
        ];

        $user = $provider->retrieveByCredentials($credentials);

        if (! $user instanceof User || ! $provider->validateCredentials($user, $credentials)) {
            return null;
        }

        if ($user->status !== 'active' || ! $user->is_active) {
            return null;
        }

        $provider->rehashPasswordIfRequired($user, $credentials);

        return $user;
    }
}
