<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Identity\TwoFactorRequirement;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor is required for some roles (D63 Q2): a signed-in user who must
 * use it and has not confirmed it yet may sign in, but every API route
 * outside a short list answers 403 with the reason two_factor_required until
 * they have. Runs after LifecycleContext (the lookup reads as the user) and
 * before the tenancy context.
 */
final class RequireTwoFactorEnrolment
{
    public const string REASON = 'two_factor_required';

    /**
     * What such a user may still do: see themselves, sign out, set up
     * two-factor (with the password confirmation in front of it), choose a
     * language, read the status catalogue, register the device, verify the
     * email.
     */
    private const array OPEN_ROUTES = [
        'api.me.show', 'logout', 'api.locale.show', 'api.locale.update', 'api.statuses.index', 'api.devices.update',
        'verification.send', 'verification.verify', 'password.confirm.store', 'password.confirmation',
        'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes',
    ];

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly TwoFactorRequirement $requirement,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*') && ! $request->routeIs(...self::OPEN_ROUTES)) {
            $user = $this->auth->guard()->user();

            if ($user instanceof User && $this->requirement->blocks($user)) {
                return new JsonResponse(['message' => __('two_factor.required'), 'reason' => self::REASON], 403);
            }
        }

        return $next($request);
    }
}
