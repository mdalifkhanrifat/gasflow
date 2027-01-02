<?php

namespace App\Providers;

use App\Actions\Identity\ConfirmTwoFactorEnrolment;
use App\Actions\Identity\FinishPasswordReset;
use App\Actions\Identity\ResetUserPassword;
use App\Actions\Identity\StartTwoFactorEnrolment;
use App\Actions\Identity\TurnOffTwoFactor;
use App\Actions\Identity\UpdateUserPassword;
use App\Http\Requests\Identity\TwoFactorChallengeRequest;
use App\Http\Responses\Identity\FailedTwoFactorChallengeResponse;
use App\Http\Responses\Identity\PasswordResetLinkResponse;
use App\Models\User;
use App\Services\Identity\RowLevelSecurityUserProvider;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Actions\CompletePasswordReset;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Authentication with Laravel Fortify (D58): JSON routes under /api/v1/auth for
 * the Vue app, no views and no sign-up. Users are read and written through the
 * row-level security user provider ("rls", D59). Fortify's own login limiter
 * stops an email from one address after five failed attempts.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A reset link request answers the same for every email.
        $this->app->singleton(SuccessfulPasswordResetLinkRequestResponse::class, PasswordResetLinkResponse::class);
        $this->app->singleton(FailedPasswordResetLinkRequestResponse::class, PasswordResetLinkResponse::class);

        // The reset's last write (remember token) runs as the user, like the password.
        $this->app->bind(CompletePasswordReset::class, FinishPasswordReset::class);

        // A wrong sign-in code is answered, not thrown, so its audit entry is kept.
        $this->app->singleton(FailedTwoFactorLoginResponse::class, FailedTwoFactorChallengeResponse::class);

        // The sign-in challenge reads its pending user as that user (D63).
        $this->app->bind(TwoFactorLoginRequest::class, TwoFactorChallengeRequest::class);

        // A new secret waits for its own first code.
        $this->app->bind(EnableTwoFactorAuthentication::class, StartTwoFactorEnrolment::class);

        // A role that requires two-factor keeps it on.
        $this->app->bind(DisableTwoFactorAuthentication::class, TurnOffTwoFactor::class);

        // The enrolment confirmation is limited like the challenge.
        $this->app->bind(ConfirmTwoFactorAuthentication::class, ConfirmTwoFactorEnrolment::class);
    }

    public function boot(): void
    {
        Auth::provider('rls', fn (Application $app, array $config) => new RowLevelSecurityUserProvider(
            $app->make('hash'),
            $config['model'],
            $app->make(DatabaseContext::class),
            $app->make(ConnectionInterface::class),
        ));

        // Five codes a minute per pending sign-in (the user from the password step).
        RateLimiter::for('two-factor', fn (Request $request) => self::answering(Limit::perMinute(5)
            ->by('two-factor:'.$request->session()->get('login.id', $request->ip()))));

        // What one address may try, whatever email it names (an office shares
        // one), and how often a signed-in user's current password may be guessed.
        // Fortify itself limits the sign-in per email and address.
        RateLimiter::for('auth', function (Request $request): Limit {
            $limit = match ($request->route()?->getName()) {
                'login.store' => Limit::perMinute(30)->by('login:'.$request->ip()),
                'password.email', 'password.update' => Limit::perMinute(10)->by('reset:'.$request->ip()),
                'user-password.update' => Limit::perMinute(6)->by('password:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                default => Limit::none(),
            };

            return $limit instanceof Unlimited ? $limit : self::answering($limit);
        });

        Fortify::authenticateUsing($this->authenticate(...));
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);

        // The link opens the Vue app's page, always on the configured address,
        // never on the Host header of the request that asked for it.
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => rtrim((string) config('app.url'), '/')
            .'/reset-password/'.$token.'?'.http_build_query(['email' => $user->email]));
    }

    private static function answering(Limit $limit): Limit
    {
        return $limit->response(fn (Request $request, array $headers) => response()->json(
            ['message' => trans('auth.throttle', ['seconds' => $headers['Retry-After'] ?? 60])],
            429,
            $headers,
        ));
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
