<?php

namespace App\Http\Controllers\Identity;

use App\Actions\Identity\ResetTwoFactor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\ResetTwoFactorRequest;
use Illuminate\Http\Response;

class TwoFactorResetController extends Controller
{
    /**
     * The platform super admin resets a user's lost two-factor sign-in (audited).
     */
    public function store(ResetTwoFactorRequest $request, string $user, ResetTwoFactor $reset): Response
    {
        $reset->handle($user, $request->string('reason')->toString(), $request->ip(), $request->userAgent());

        return response()->noContent();
    }
}
