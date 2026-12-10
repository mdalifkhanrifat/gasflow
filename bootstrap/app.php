<?php

use App\Exceptions\Lifecycle\LifecycleViolation;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureLicensed;
use App\Http\Middleware\LifecycleContext;
use App\Http\Middleware\RequestContext;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\RequireRecentPassword;
use App\Http\Middleware\RequireTwoFactorEnrolment;
use App\Http\Middleware\ResolveBuildingContext;
use App\Http\Middleware\ResolveOrganizationContext;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetPostgresTenantContext;
use App\Http\Middleware\TrackAccessSession;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Correlation id first, so every response, log line and trail row carries it.
        $middleware->prepend(AssignRequestId::class);

        // Links in emails use the app's address: in production a request for
        // another Host is refused (Laravel skips this check locally and in tests).
        $middleware->trustHosts();

        // A guest following a link that needs a signed-in user lands on the Vue sign-in page.
        $middleware->redirectGuestsTo('/login');

        // One alias() call: each call replaces the earlier aliases.
        $middleware->alias([
            // Password confirmation answers the JSON API with its reason (423 also means a locked license).
            'password.confirm' => RequireRecentPassword::class,
            // feature:<code> — a module route needs the feature in the context's plan and the license (D73-3).
            'feature' => RequireFeature::class,
        ]);

        // The session's language before any rate limit answers (Laravel runs
        // throttle middleware ahead of the group's own).
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: SetLocale::class);

        // A revoked access session signs its request out before `auth` lets it through (D65-5).
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: TrackAccessSession::class);

        $middleware->web(append: [
            SetLocale::class,
            // Read-only lock without a valid license; refused writes never open a transaction.
            EnsureLicensed::class,
            // Device, IP city and GPS for the activity trail (before LifecycleContext).
            RequestContext::class,
            // The sign-in's access session (app.session_id), last seen once a minute.
            TrackAccessSession::class,
            // One transaction per request, the user and request values applied at BEGIN.
            LifecycleContext::class,
            // Users whose role requires two-factor reach only its setup until it is on (D63).
            RequireTwoFactorEnrolment::class,
            // Inside it: the organization from the user's active membership (never a
            // client id), then app.organization_id, then a building of that organization.
            ResolveOrganizationContext::class,
            SetPostgresTenantContext::class,
            ResolveBuildingContext::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Changes refused by the database lifecycle rules become 422 validation errors.
        $exceptions->map(
            fn (QueryException $exception) => LifecycleViolation::fromQueryException($exception) ?? $exception,
        );

        // The API answers in JSON, except the email verification link, which a
        // browser opens from the email (a guest is sent to the sign-in page).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->expectsJson()
                || ($request->is('api/*') && ! $request->routeIs('verification.verify')),
        );
    })->create();
