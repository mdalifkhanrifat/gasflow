<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who reads the trail of an organization, and the licences (Phase 11A, design
 * V7.85; owner, 2027-01-02). Measured before: any member read the whole trail
 * of the organization and wrote entries of their own into its audit log, and
 * any member wrote a license signing key.
 *
 * - The trail of an organization (audit_logs, data_change_logs,
 *   status_change_logs) is read by whoever holds audit.view there; everyone
 *   else reads only what they did themselves. Entries without an
 *   organization stay as they were (D60).
 * - An audit entry of an organization is written by a holder of audit.view
 *   too, which a platform super admin is in every organization.
 * - The licence tables are read by the platform, and written by nobody until
 *   licences are issued from the app (Phase 11G).
 */
return new class extends Migration
{
    private const array LICENCE_TABLES = ['installation_licenses', 'license_activations', 'license_check_ins', 'license_signing_keys', 'licenses'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- The permission is asked once a statement, not once a row.
            ALTER POLICY data_change_logs_scope ON data_change_logs
              USING ((organization_id = app_current_organization_id()
                  AND (actor_user_id = app_current_user_id() OR (SELECT app_current_user_has_permission('audit.view'))))
                OR (organization_id IS NULL AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())));
            ALTER POLICY status_change_logs_scope ON status_change_logs
              USING ((organization_id = app_current_organization_id()
                  AND (actor_user_id = app_current_user_id() OR (SELECT app_current_user_has_permission('audit.view'))))
                OR (organization_id IS NULL AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())));
            ALTER POLICY audit_logs_org_scope ON audit_logs
              USING ((organization_id = app_current_organization_id()
                  AND (actor_user_id = app_current_user_id() OR (SELECT app_current_user_has_permission('audit.view'))))
                OR (organization_id IS NULL AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())))
              WITH CHECK ((organization_id = app_current_organization_id() AND (SELECT app_current_user_has_permission('audit.view')))
                OR (organization_id IS NULL AND actor_user_id = app_current_user_id()));
            SQL);

        foreach (self::LICENCE_TABLES as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_scope ON {$table} USING (app_current_user_is_platform_admin()) WITH CHECK (false);
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::LICENCE_TABLES as $table) {
            DB::unprepared(<<<SQL
                DROP POLICY {$table}_scope ON {$table};
                ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY;
                ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY;
                SQL);
        }

        foreach (['data_change_logs' => 'data_change_logs_scope', 'status_change_logs' => 'status_change_logs_scope', 'audit_logs' => 'audit_logs_org_scope'] as $table => $policy) {
            DB::unprepared(<<<SQL
                ALTER POLICY {$policy} ON {$table}
                  USING (organization_id = app_current_organization_id()
                    OR (organization_id IS NULL AND (actor_user_id = app_current_user_id() OR app_current_user_is_platform_admin())));
                SQL);
        }
        DB::unprepared(<<<'SQL'
            ALTER POLICY audit_logs_org_scope ON audit_logs
              WITH CHECK (organization_id = app_current_organization_id() OR (organization_id IS NULL AND actor_user_id = app_current_user_id()));
            SQL);
    }
};
