<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An ended access session stays ended (owner decision D73-5 and D74, design
 * V7.38). Measured before: its user set an ended or revoked session active
 * again with its end cleared (a revoked session came back), rewrote when and
 * why it ended, moved its last activity past the end, and wrote a status that
 * disagreed with the end (expired without an end, active with a revoked end).
 *
 * - Enforced transitions active -> ended / expired / revoked, no permission
 *   (the row-level security policy already keeps the write to the session's
 *   own user; the idle sweep is the integrity task of V7.38); a session is
 *   inserted active.
 * - ended_at and end_reason are written once.
 * - last_seen_at changes only while the session is active.
 * - access_session_end_matches_status(): active has no end; ended was a
 *   sign-out (logout, replaced), expired and revoked carry their own reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'access_sessions';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code, requires_reason) VALUES
              ('access_sessions', 'active', 'ended',   NULL, false),
              ('access_sessions', 'active', 'expired', NULL, false),
              ('access_sessions', 'active', 'revoked', NULL, false);

            CREATE OR REPLACE FUNCTION access_session_end_matches_status(p_status TEXT, p_ended_at TIMESTAMPTZ, p_end_reason TEXT)
            RETURNS BOOLEAN LANGUAGE sql IMMUTABLE AS $$
              SELECT CASE p_status
                       WHEN 'active' THEN p_ended_at IS NULL
                       WHEN 'ended' THEN p_ended_at IS NOT NULL AND p_end_reason IN ('logout', 'replaced')
                       WHEN 'expired' THEN p_ended_at IS NOT NULL AND p_end_reason = 'expired'
                       WHEN 'revoked' THEN p_ended_at IS NOT NULL AND p_end_reason = 'revoked'
                       ELSE true
                     END
            $$;
            ALTER TABLE access_sessions
              ADD CONSTRAINT ck_access_sessions_end_matches_status
                CHECK (access_session_end_matches_status(status, ended_at, end_reason));
            SQL);

        LifecycleSchema::writeOnce('access_sessions', ['ended_at', 'end_reason'], name: 'end');
        LifecycleSchema::freezeColumns('access_sessions', ['last_seen_at'], editableStatuses: ['active'], name: 'seen');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_access_sessions_freeze_seen ON access_sessions;
            DROP TRIGGER IF EXISTS trg_access_sessions_write_once_end ON access_sessions;
            ALTER TABLE access_sessions DROP CONSTRAINT IF EXISTS ck_access_sessions_end_matches_status;
            DROP FUNCTION IF EXISTS access_session_end_matches_status(TEXT, TIMESTAMPTZ, TEXT);
            DELETE FROM status_transitions WHERE entity_name = 'access_sessions';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'access_sessions';
            SQL);
    }
};
