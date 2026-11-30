<?php

namespace App\Actions\Identity;

use App\Actions\Audit\RecordAuditEntry;
use App\Models\Identity\AccessSession;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Resets the two-factor sign-in of a user who lost the authenticator and
 * every recovery code (D64-3, D65-5). The platform super admin asks with a
 * recent password and a written reason; the reset is written as that user,
 * like a password reset (an account changes only by its own user, V7.32):
 * secret and recovery codes cleared, remember-me token renewed, every open
 * access session revoked (its next request is signed out). A role that
 * requires two-factor asks for enrolment again at the next sign-in. The
 * audit entry (mfa.reset, with the reason) is the super admin's, in the
 * organization they are switched into.
 */
final class ResetTwoFactor
{
    public const string AUDIT_ACTION = 'mfa.reset';

    public function __construct(
        private readonly DatabaseContext $database,
        private readonly TenantContext $tenant,
        private readonly RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ModelNotFoundException for a user out of reach, the same as an unknown one
     */
    public function handle(string $publicId, string $reason, ?string $ipAddress, ?string $userAgent): User
    {
        $target = User::query()->where('public_id', $publicId)->first();

        if ($target === null || Gate::denies('resetTwoFactor', $target)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }

        $this->database->temporarily(['user_id' => $target->id], function () use ($target): void {
            $target->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'remember_token' => Str::random(60),
            ])->save();

            AccessSession::query()
                ->where('user_id', $target->id)
                ->whereNull('ended_at')
                ->update(['status' => 'revoked', 'ended_at' => Date::now(), 'end_reason' => 'revoked']);
        });

        $this->audit->handle($this->tenant->organization()?->id, self::AUDIT_ACTION, 'users', $target->id, $ipAddress, $userAgent, $reason);

        return $target;
    }
}
