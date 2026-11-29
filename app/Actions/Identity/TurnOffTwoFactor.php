<?php

namespace App\Actions\Identity;

use App\Models\User;
use App\Services\Identity\TwoFactorRequirement;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Fortify's "turn two-factor off", refused for a user whose role requires
 * it (D63 Q2). Such a user moves to a new authenticator app by making a new
 * secret instead.
 */
final class TurnOffTwoFactor extends DisableTwoFactorAuthentication
{
    public function __construct(private readonly TwoFactorRequirement $requirement) {}

    public function __invoke($user)
    {
        if ($user instanceof User && $this->requirement->appliesTo($user)) {
            throw ValidationException::withMessages(['two_factor' => [__('two_factor.cannot_disable')]]);
        }

        parent::__invoke($user);
    }
}
