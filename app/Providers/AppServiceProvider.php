<?php

namespace App\Providers;

use App\Models\Buildings\Building;
use App\Models\User;
use App\Services\Authorization\Permissions;
use App\Services\Notifications\LoggedSms;
use App\Services\Notifications\SmsSender;
use App\Services\Sessions\SharedSessionManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Until organizations have an SMS account (Phase 10D).
        $this->app->bind(SmsSender::class, LoggedSms::class);
        $this->app->singleton('session', fn (Application $app): SharedSessionManager => new SharedSessionManager($app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configurePermissions();
    }

    /**
     * Every permission code is a Gate ability (`can('membership.invite')`,
     * `can('building_membership.assign', $building)`), answered for the
     * request's user only; the policies add the record checks.
     */
    protected function configurePermissions(): void
    {
        Gate::before(function (User $user, string $ability, array $arguments): ?bool {
            if (! Permissions::isCode($ability)) {
                return null;
            }

            $permissions = app(Permissions::class);
            $building = $arguments[0] ?? null;

            return $permissions->isFor($user) && $permissions->holds($ability, $building instanceof Building ? $building : null);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Timestamps keep microseconds, like the design's TIMESTAMPTZ columns and
        // the lifecycle columns (Laravel's default would cut them to seconds).
        Schema::defaultTimePrecision(null);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
