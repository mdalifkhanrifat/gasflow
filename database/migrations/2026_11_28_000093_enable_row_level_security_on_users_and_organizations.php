<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security on the identity tables D52 left for Phase 4 (owner
 * decisions D58 and D59, design V7.27), ENABLE + FORCE, one policy each:
 *
 * - users: visible as the own row, a member of the context organization, or a
 *   user the current user created (an invitation returns its new user before
 *   the membership exists). Written as the own row or a member of the context
 *   organization; a new user only by its creator inside an organization
 *   context or as a platform super admin. Nobody signs up alone.
 * - organizations: visible as the context organization, one the user is a
 *   member of, or one the user created. Written only as the context
 *   organization; a new one only by a platform super admin.
 * - platform_user_roles: the user's own roles; a platform super admin sees and
 *   grants all of them (app_current_user_is_platform_admin() reads them as the
 *   integrity role, so the policy does not recurse).
 *
 * One policy covers every command, so an insert and an update share the write
 * rule: the "created by" part of it also needs the organization context or the
 * super admin, which an update of the own row or a member never does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE POLICY users_scope ON users
              USING (
                id = app_current_user_id()
                OR created_by = app_current_user_id()
                OR EXISTS (SELECT 1 FROM organization_memberships m
                           WHERE m.user_id = users.id AND m.organization_id = app_current_organization_id()
                             AND NOT m.is_deleted)
              )
              WITH CHECK (
                id = app_current_user_id()
                OR EXISTS (SELECT 1 FROM organization_memberships m
                           WHERE m.user_id = users.id AND m.organization_id = app_current_organization_id()
                             AND NOT m.is_deleted)
                OR (created_by = app_current_user_id()
                    AND (app_current_organization_id() IS NOT NULL OR app_current_user_is_platform_admin()))
              );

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

            CREATE POLICY platform_user_roles_scope ON platform_user_roles
              USING (user_id = app_current_user_id() OR app_current_user_is_platform_admin())
              WITH CHECK (app_current_user_is_platform_admin());

            ALTER TABLE users ENABLE ROW LEVEL SECURITY;
            ALTER TABLE users FORCE ROW LEVEL SECURITY;
            ALTER TABLE organizations ENABLE ROW LEVEL SECURITY;
            ALTER TABLE organizations FORCE ROW LEVEL SECURITY;
            ALTER TABLE platform_user_roles ENABLE ROW LEVEL SECURITY;
            ALTER TABLE platform_user_roles FORCE ROW LEVEL SECURITY;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS users_scope ON users;
            DROP POLICY IF EXISTS organizations_scope ON organizations;
            DROP POLICY IF EXISTS platform_user_roles_scope ON platform_user_roles;
            ALTER TABLE users NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE users DISABLE ROW LEVEL SECURITY;
            ALTER TABLE organizations NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE organizations DISABLE ROW LEVEL SECURITY;
            ALTER TABLE platform_user_roles NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE platform_user_roles DISABLE ROW LEVEL SECURITY;
            SQL);
    }
};
