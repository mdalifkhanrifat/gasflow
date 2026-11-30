<?php

namespace App\Console\Commands\Identity;

use App\Actions\Identity\ResetTwoFactor;
use App\Console\Commands\Lifecycle\MaintenanceOverrideCommand;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Resets the two-factor sign-in of a locked-out platform super admin, who has
 * nobody above them to ask (D64-3, D65-5). The same reset as the API's
 * (secret and recovery codes cleared, remember-me token renewed, open
 * sessions revoked, audit entry mfa.reset with the reason), handed to the
 * logged maintenance override (gasflow:maintenance): an operator machine, a
 * reason, a preview and a typed confirmation; the override log records it.
 * The statements run as that user (their own row, own sessions, and an audit
 * entry without an organization, which is its actor's).
 */
class ResetTwoFactorCommand extends Command
{
    protected $signature = 'identity:reset-two-factor
        {email : The locked-out user\'s email}
        {--reason= : Why the reset is made (asked when missing)}';

    protected $description = 'Reset the two-factor sign-in of a locked-out user under the maintenance override';

    public function handle(): int
    {
        $userId = DB::connection(MaintenanceOverrideCommand::CONNECTION)
            ->scalar('select auth_user_id_for_email(?)', [mb_strtolower(trim((string) $this->argument('email')))]);

        if ($userId === null) {
            $this->components->error('No user has this email.');

            return self::FAILURE;
        }

        $userId = (int) $userId;
        $token = Str::random(60);
        $reason = $this->option('reason') ?? $this->ask('Why is the two-factor sign-in reset? (at least '.MaintenanceOverrideCommand::MIN_REASON_LENGTH.' characters)');

        return $this->call('gasflow:maintenance', [
            '--sql' => [
                "update users set two_factor_secret = null, two_factor_recovery_codes = null, two_factor_confirmed_at = null, remember_token = '{$token}' where id = {$userId}",
                "update access_sessions set status = 'revoked', ended_at = now(), end_reason = 'revoked' where user_id = {$userId} and ended_at is null",
                "insert into audit_logs (actor_user_id, action, subject_type, subject_id, reason) values ({$userId}, '".ResetTwoFactor::AUDIT_ACTION."', 'users', {$userId}, ".DB::connection(MaintenanceOverrideCommand::CONNECTION)->getPdo()->quote((string) $reason).')',
            ],
            '--reason' => $reason,
            '--user' => (string) $userId,
        ]);
    }
}
