<?php

namespace App\Listeners\Identity;

use App\Actions\Audit\RecordAuditEntry;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Http\Request;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

/**
 * Two-factor events in the audit log (D63 Q4): switched on (confirmed),
 * switched off, recovery codes regenerated, a recovery code used, a failed
 * sign-in challenge. They belong to the user, not to an organization, so the
 * entry has none and is written as the user (the challenge runs before
 * anyone is signed in), with the request's IP address and user agent.
 */
final class RecordTwoFactorAudit
{
    public function __construct(
        private readonly RecordAuditEntry $audit,
        private readonly DatabaseContext $database,
        private readonly Request $request,
    ) {}

    public function handle(
        TwoFactorAuthenticationConfirmed|TwoFactorAuthenticationDisabled|RecoveryCodesGenerated|RecoveryCodeReplaced|TwoFactorAuthenticationFailed $event,
    ): void {
        if (! $event->user instanceof User) {
            return;
        }

        $action = match (true) {
            $event instanceof TwoFactorAuthenticationConfirmed => 'mfa.enabled',
            $event instanceof TwoFactorAuthenticationDisabled => 'mfa.disabled',
            $event instanceof RecoveryCodesGenerated => 'mfa.recovery_codes_regenerated',
            $event instanceof RecoveryCodeReplaced => 'mfa.recovery_code_used',
            default => 'mfa.challenge_failed',
        };
        $user = $event->user;

        $this->database->temporarily(['user_id' => $user->id], fn () => $this->audit->handle(
            null, $action, 'users', $user->id, $this->request->ip(), $this->request->userAgent(),
        ));
    }
}
