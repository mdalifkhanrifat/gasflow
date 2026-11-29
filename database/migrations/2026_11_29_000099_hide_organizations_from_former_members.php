<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An organization is visible to its invited and active members only (owner
 * decision D61-4, design V7.29). A suspended or revoked member saw it before,
 * because the policy counted every membership that was not deleted
 * (measured). The users policy still shows all members of the context
 * organization to its administrators.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS organizations_scope ON organizations;
            CREATE POLICY organizations_scope ON organizations
              USING (
                id = app_current_organization_id()
                OR created_by = app_current_user_id()
                OR EXISTS (SELECT 1 FROM organization_memberships m
                           WHERE m.organization_id = organizations.id AND m.user_id = app_current_user_id()
                             AND m.status IN ('invited', 'active') AND NOT m.is_deleted)
              )
              WITH CHECK (
                id = app_current_organization_id()
                OR (created_by = app_current_user_id() AND app_current_user_is_platform_admin())
              );
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS organizations_scope ON organizations;
            CREATE POLICY organizations_scope ON organizations
              USING (
                id = app_current_organization_id()
                OR created_by = app_current_user_id()
                OR EXISTS (SELECT 1 FROM organization_memberships m
                           WHERE m.organization_id = organizations.id AND m.user_id = app_current_user_id()
                             AND NOT m.is_deleted)
              )
              WITH CHECK (
                id = app_current_organization_id()
                OR (created_by = app_current_user_id() AND app_current_user_is_platform_admin())
              );
            SQL);
    }
};
