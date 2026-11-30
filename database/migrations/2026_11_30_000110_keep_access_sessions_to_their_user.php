<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An access session is written only by its own user (owner decision D65-4,
 * design V7.32). Measured before: every member of an organization saw and
 * changed the other members' sessions in that organization (a staff member
 * revoked another member's session).
 *
 * - visible: the own sessions, and the context organization's sessions to a
 *   holder of membership.view there (an admin's "who is online");
 * - written: only the own sessions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS access_sessions_scope ON access_sessions;
            CREATE POLICY access_sessions_scope ON access_sessions
              USING (user_id = app_current_user_id()
                     OR (organization_id IS NOT NULL AND organization_id = app_current_organization_id()
                         AND app_current_user_has_permission('membership.view')))
              WITH CHECK (user_id = app_current_user_id());
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS access_sessions_scope ON access_sessions;
            CREATE POLICY access_sessions_scope ON access_sessions
              USING ((organization_id IS NOT NULL AND organization_id = app_current_organization_id())
                     OR user_id = app_current_user_id())
              WITH CHECK ((organization_id IS NOT NULL AND organization_id = app_current_organization_id())
                          OR user_id = app_current_user_id());
            SQL);
    }
};
