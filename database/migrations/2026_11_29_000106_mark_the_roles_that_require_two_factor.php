<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-factor sign-in is required for some roles (owner decision D63 Q2,
 * D58 Q5, design V7.31).
 *
 * - roles.requires_mfa: seeded true for platform.super_admin and
 *   organization.admin; like the rest of the catalogue it changes only by
 *   migration (D62).
 * - app_current_user_requires_mfa(): whether the context user holds such a
 *   role: an active platform role, or the role in any working membership (an
 *   active, switched-on membership of an organization that is switched on),
 *   in whichever organization, so the requirement follows the user and not
 *   the request's context. A lookup owned by gasflow_integrity, like the
 *   permission lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE roles ADD COLUMN requires_mfa BOOLEAN NOT NULL DEFAULT FALSE;
            UPDATE roles SET requires_mfa = TRUE WHERE code IN ('platform.super_admin', 'organization.admin');

            CREATE OR REPLACE FUNCTION app_current_user_requires_mfa()
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              WITH live_user AS (
                SELECT u.id FROM users u
                 WHERE u.id = app_current_user_id() AND u.is_active AND NOT u.is_deleted
              ),
              held_roles AS (
                SELECT pur.role_id FROM platform_user_roles pur
                  JOIN live_user lu ON lu.id = pur.user_id
                 WHERE pur.is_active AND NOT pur.is_deleted
                UNION
                SELECT mr.role_id FROM membership_roles mr
                  JOIN organization_memberships m ON m.id = mr.membership_id
                  JOIN organizations o ON o.id = m.organization_id
                  JOIN live_user lu ON lu.id = m.user_id
                 WHERE mr.is_active AND NOT mr.is_deleted
                   AND m.status = 'active' AND m.is_active AND NOT m.is_deleted
                   AND o.is_active AND NOT o.is_deleted
              )
              SELECT EXISTS (
                SELECT 1 FROM held_roles h
                  JOIN roles r ON r.id = h.role_id AND r.requires_mfa AND r.is_active AND NOT r.is_deleted
              )
            $$;

            REVOKE EXECUTE ON FUNCTION app_current_user_requires_mfa() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app_current_user_requires_mfa() TO gasflow_app, gasflow_maintenance;
            SELECT adopt_integrity_lookup('app_current_user_requires_mfa()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS app_current_user_requires_mfa();
            ALTER TABLE roles DROP COLUMN requires_mfa;
            SQL);
    }
};
