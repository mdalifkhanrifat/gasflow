<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Idle access sessions expire (owner decisions D73-5 and D74, design V7.38).
 * Measured before: a job without a context changed 0 sessions (row-level
 * security keeps a session to its own user), so a session left open by a
 * closed browser stayed active for ever (41 on the dev database).
 *
 * - adopt_integrity_task(): an integrity task is a VOLATILE function (not a
 *   trigger) that writes across row-level security as gasflow_integrity, and
 *   only what that role's column grants allow. The idle sweep is the first;
 *   the grant expiry job (Phase 10) is the next.
 * - expire_idle_access_sessions(idle): every active session not seen for
 *   longer than idle becomes expired (end now, reason expired); returns how
 *   many. The idle time comes from the caller (the application's setting,
 *   D74), never below 15 minutes (the "online now" window), so no caller
 *   signs everybody out.
 * - gasflow_integrity may change the status, end and reason of a session.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION adopt_integrity_task(p_function REGPROCEDURE) RETURNS VOID LANGUAGE plpgsql AS $$
            BEGIN
              IF (SELECT prorettype FROM pg_proc WHERE oid = p_function) = 'trigger'::regtype THEN
                RAISE EXCEPTION '% is a trigger function: adopt it with adopt_integrity_check()', p_function;
              END IF;
              IF (SELECT provolatile FROM pg_proc WHERE oid = p_function) <> 'v' THEN
                RAISE EXCEPTION '% does not write: adopt a read-only function with adopt_integrity_lookup()', p_function;
              END IF;
              EXECUTE format('ALTER FUNCTION %s OWNER TO gasflow_integrity', p_function);
              EXECUTE format('ALTER FUNCTION %s SECURITY DEFINER SET search_path = public, pg_temp', p_function);
            END; $$;
            REVOKE EXECUTE ON FUNCTION adopt_integrity_task(REGPROCEDURE) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            GRANT UPDATE (status, ended_at, end_reason) ON access_sessions TO gasflow_integrity;

            CREATE OR REPLACE FUNCTION expire_idle_access_sessions(p_idle INTERVAL) RETURNS INTEGER LANGUAGE plpgsql AS $$
            DECLARE
              expired INTEGER;
            BEGIN
              IF p_idle IS NULL OR p_idle < INTERVAL '15 minutes' THEN
                RAISE EXCEPTION 'An idle access session expires after 15 minutes at the earliest, not %', COALESCE(p_idle::TEXT, 'NULL')
                  USING ERRCODE = 'invalid_parameter_value';
              END IF;
              UPDATE access_sessions
                 SET status = 'expired', ended_at = clock_timestamp(), end_reason = 'expired'
               WHERE status = 'active' AND ended_at IS NULL AND NOT is_deleted
                 AND last_seen_at < clock_timestamp() - p_idle;
              GET DIAGNOSTICS expired = ROW_COUNT;
              RETURN expired;
            END; $$;
            REVOKE EXECUTE ON FUNCTION expire_idle_access_sessions(INTERVAL) FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION expire_idle_access_sessions(INTERVAL) TO gasflow_app;
            SELECT adopt_integrity_task('expire_idle_access_sessions(interval)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS expire_idle_access_sessions(INTERVAL);
            REVOKE UPDATE (status, ended_at, end_reason) ON access_sessions FROM gasflow_integrity;
            DROP FUNCTION IF EXISTS adopt_integrity_task(REGPROCEDURE);
            SQL);
    }
};
