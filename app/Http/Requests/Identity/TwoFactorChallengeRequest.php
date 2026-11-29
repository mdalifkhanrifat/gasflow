<?php

namespace App\Http\Requests\Identity;

use App\Models\User;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's sign-in challenge (password done, code next), with the user
 * read through the guard's row-level security provider: between the two
 * steps nobody is signed in, so a plain User::find() sees no row (D63, M2).
 * A user who stopped being active since the password step fails like a
 * wrong code.
 */
final class TwoFactorChallengeRequest extends TwoFactorLoginRequest
{
    public function hasChallengedUser()
    {
        return $this->challengedUser !== null || $this->pendingUser() !== null;
    }

    public function challengedUser()
    {
        if ($this->challengedUser !== null) {
            return $this->challengedUser;
        }

        $user = $this->pendingUser();

        if ($user === null) {
            throw new HttpResponseException(app(FailedTwoFactorLoginResponse::class)->toResponse($this));
        }

        return $this->challengedUser = $user;
    }

    private function pendingUser(): ?User
    {
        $id = $this->session()->get('login.id');
        $user = is_int($id) || is_string($id) ? app(StatefulGuard::class)->getProvider()->retrieveById($id) : null;

        return $user instanceof User && $user->status === 'active' && $user->is_active ? $user : null;
    }
}
