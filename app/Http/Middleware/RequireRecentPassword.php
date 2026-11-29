<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\JsonResponse;

/**
 * Laravel's password.confirm middleware for the JSON API: two-factor
 * enrolment, recovery codes and turning two-factor off need a password
 * confirmed in the last auth.password_timeout seconds
 * (POST /api/v1/auth/user/confirm-password). Laravel answers 423 with an
 * English message; 423 also means a locked license here (D34), so the answer
 * names its reason and speaks the session's language.
 */
final class RequireRecentPassword extends RequirePassword
{
    public const string REASON = 'password_confirmation_required';

    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        $timeout = $passwordTimeoutSeconds === null ? null : (int) $passwordTimeoutSeconds;

        if ($request->expectsJson() && $this->shouldConfirmPassword($request, $timeout)) {
            return new JsonResponse(['message' => __('two_factor.password_confirmation_required'), 'reason' => self::REASON], 423);
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
