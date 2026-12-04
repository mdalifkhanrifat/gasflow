<?php

namespace App\Actions\Identity;

use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * Sets a forgotten password from a valid reset link (Fortify). Nobody is
 * signed in, so the user's row is written as that user: under row-level
 * security the update would otherwise change no row, without an error (D59).
 * Every open session of the user is signed out (D71-1).
 */
final class ResetUserPassword implements ResetsUserPasswords
{
    public function __construct(
        private readonly DatabaseContext $context,
        private readonly RevokeAccess $revoke,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        $validated = Validator::make($input, [
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ])->validate();

        $this->context->temporarily(['user_id' => $user->id], function () use ($user, $validated): void {
            $user->forceFill(['password' => $validated['password']])->save();
            $this->revoke->otherSessions($user, null);
        });
    }
}
