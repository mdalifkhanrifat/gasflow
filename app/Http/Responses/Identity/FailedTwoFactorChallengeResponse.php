<?php

namespace App\Http\Responses\Identity;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;

/**
 * A wrong sign-in code, answered like Fortify's JSON validation error (422,
 * the code or recovery code field) but returned instead of thrown: the
 * request's transaction then commits, so the failed attempt stays in the
 * audit log (D63).
 */
final class FailedTwoFactorChallengeResponse implements FailedTwoFactorLoginResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): JsonResponse
    {
        [$field, $message] = $request->filled('recovery_code')
            ? ['recovery_code', __('The provided two factor recovery code was invalid.')]
            : ['code', __('The provided two factor authentication code was invalid.')];

        return new JsonResponse(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
