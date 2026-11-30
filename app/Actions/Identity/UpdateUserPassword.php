<?php

namespace App\Actions\Identity;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

/**
 * A signed-in user changes their password (Fortify, Profile page): the
 * current one first, then a new one twice. The request runs as that user,
 * so the account changes by its own user (V7.32).
 */
final class UpdateUserPassword implements UpdatesUserPasswords
{
    /**
     * @param  User  $user
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update($user, array $input): void
    {
        $validated = Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', Password::default(), 'confirmed', 'different:current_password'],
        ])->validateWithBag('updatePassword');

        $user->forceFill(['password' => $validated['password']])->save();
    }
}
