<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second factor of a sign-in (owner decision D63 Q3, design V7.31):
 * access_sessions.mfa_method is 'totp' or 'recovery_code', NULL while no
 * second factor was passed. Written by the sign-in challenge, or by
 * confirming two-factor enrolment during the session, and written once
 * (generic writeOnce(), V7.24).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE access_sessions
              ADD COLUMN mfa_method VARCHAR(16),
              ADD CONSTRAINT ck_access_sessions_mfa_method CHECK (mfa_method IN ('totp', 'recovery_code'))
            SQL);

        LifecycleSchema::writeOnce('access_sessions', ['mfa_method'], 'second_factor');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_access_sessions_write_once_second_factor ON access_sessions;
            ALTER TABLE access_sessions DROP COLUMN mfa_method;
            SQL);
    }
};
