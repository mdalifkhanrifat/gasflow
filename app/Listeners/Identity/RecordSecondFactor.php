<?php

namespace App\Listeners\Identity;

use App\Models\Identity\AccessSession;
use App\Services\Identity\TrackedAccessSession;
use Illuminate\Http\Request;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

/**
 * Which second factor a sign-in passed (D63 Q3, access_sessions.mfa_method).
 *
 * In the sign-in challenge Fortify reports the code before it signs the
 * user in: a used recovery code first, then a valid code for either kind.
 * The method is kept on the request for RecordAccessSession, which starts
 * the access session on the Login event that follows. Confirming
 * enrolment with a first code during a session marks that session (written
 * once by the database).
 */
final class RecordSecondFactor
{
    public const string REQUEST_ATTRIBUTE = 'second_factor';

    public function __construct(private readonly Request $request) {}

    public function handle(RecoveryCodeReplaced|ValidTwoFactorAuthenticationCodeProvided|TwoFactorAuthenticationConfirmed $event): void
    {
        if ($event instanceof RecoveryCodeReplaced) {
            $this->request->attributes->set(self::REQUEST_ATTRIBUTE, 'recovery_code');
        } elseif ($event instanceof ValidTwoFactorAuthenticationCodeProvided) {
            if (! $this->request->attributes->has(self::REQUEST_ATTRIBUTE)) {
                $this->request->attributes->set(self::REQUEST_ATTRIBUTE, 'totp');
            }
        } elseif ($this->request->hasSession()) {
            $tracked = TrackedAccessSession::from($this->request->session());

            if ($tracked !== null) {
                AccessSession::query()->whereKey($tracked->id)->whereNull('mfa_method')->update(['mfa_method' => 'totp']);
            }
        }
    }
}
