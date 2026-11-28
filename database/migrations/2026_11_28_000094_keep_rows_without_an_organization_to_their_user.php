<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rows without an organization belong to their user, not to everyone without
 * an organization context (owner decision D60, design V7.28).
 *
 * The policies compared organization_id IS NOT DISTINCT FROM the context
 * organization, which is true when both are NULL: a signed-in user without an
 * organization context (every sign-in until the tenancy middleware) saw every
 * other user's access sessions and their trail of users and devices.
 *
 * - access_sessions: the context organization's sessions, or the own ones;
 *   written only under the same rule.
 * - data_change_logs, status_change_logs: the context organization's trail;
 *   a row without an organization only to its actor or a platform super
 *   admin. Only the trail triggers write, under the unchanged write rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS access_sessions_scope ON access_sessions;
            CREATE POLICY access_sessions_scope ON access_sessions
              USING ((organization_id IS NOT NULL AND organization_id = app_current_organization_id())
                     OR user_id = app_current_user_id())
              WITH CHECK ((organization_id IS NOT NULL AND organization_id = app_current_organization_id())
                          OR user_id = app_current_user_id());

            DROP POLICY IF EXISTS data_change_logs_scope ON data_change_logs;
            CREATE POLICY data_change_logs_scope ON data_change_logs
              USING (organization_id = app_current_organization_id()
                     OR (organization_id IS NULL
                         AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())))
              WITH CHECK (organization_id IS NOT DISTINCT FROM app_current_organization_id());

            DROP POLICY IF EXISTS status_change_logs_scope ON status_change_logs;
            CREATE POLICY status_change_logs_scope ON status_change_logs
              USING (organization_id = app_current_organization_id()
                     OR (organization_id IS NULL
                         AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())))
              WITH CHECK (organization_id IS NOT DISTINCT FROM app_current_organization_id());
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS access_sessions_scope ON access_sessions;
            CREATE POLICY access_sessions_scope ON access_sessions
              USING (organization_id IS NOT DISTINCT FROM app_current_organization_id()
                     OR user_id = app_current_user_id())
              WITH CHECK (organization_id IS NOT DISTINCT FROM app_current_organization_id()
                          OR user_id = app_current_user_id());

            DROP POLICY IF EXISTS data_change_logs_scope ON data_change_logs;
            CREATE POLICY data_change_logs_scope ON data_change_logs
              USING (organization_id IS NOT DISTINCT FROM app_current_organization_id())
              WITH CHECK (organization_id IS NOT DISTINCT FROM app_current_organization_id());

            DROP POLICY IF EXISTS status_change_logs_scope ON status_change_logs;
            CREATE POLICY status_change_logs_scope ON status_change_logs
              USING (organization_id IS NOT DISTINCT FROM app_current_organization_id())
              WITH CHECK (organization_id IS NOT DISTINCT FROM app_current_organization_id());
            SQL);
    }
};
