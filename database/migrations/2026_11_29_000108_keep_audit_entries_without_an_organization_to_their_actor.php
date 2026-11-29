<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An audit entry without an organization belongs to its actor (owner
 * decision D63 Q4, design V7.31, as D60 for the trails): a user's own
 * events, such as turning two-factor on, belong to no organization.
 *
 * Visible to the actor and the platform super admin; written only by the
 * actor (actor_user_id comes from app.user_id, V7.29). Entries of an
 * organization keep their rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS audit_logs_org_scope ON audit_logs;
            CREATE POLICY audit_logs_org_scope ON audit_logs
              USING (organization_id = app_current_organization_id()
                     OR (organization_id IS NULL
                         AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())))
              WITH CHECK (organization_id = app_current_organization_id()
                          OR (organization_id IS NULL AND actor_user_id = app_current_user_id()));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS audit_logs_org_scope ON audit_logs;
            CREATE POLICY audit_logs_org_scope ON audit_logs
              USING (organization_id = app_current_organization_id())
              WITH CHECK (organization_id = app_current_organization_id());
            SQL);
    }
};
