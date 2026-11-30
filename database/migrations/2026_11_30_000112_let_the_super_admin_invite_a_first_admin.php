<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The first admin of an organization (owner decision D65-2, design V7.32).
 * Measured before: the platform super admin created the organization and
 * the user, but could neither add the membership (membership.invite) nor
 * give it a role (membership.assign_role), so a new organization had no way
 * to its first admin.
 *
 * - permissions.bootstrap_permission_code: while no invited or active member
 *   of the context organization holds a code, a holder of its bootstrap code
 *   holds it too (only there, and only until then).
 * - app_current_user_permissions(): adds those codes, so the application's
 *   Gate and the database rules still ask one lookup.
 * - Seeded: membership.invite and membership.assign_role by
 *   organization.create. The super admin invites the first admin of a new
 *   organization (or of one that lost every admin); once an admin is
 *   invited, they hold nothing there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE permissions
              ADD COLUMN bootstrap_permission_code VARCHAR(120) REFERENCES permissions(code),
              ADD CONSTRAINT ck_permissions_bootstrap_other CHECK (bootstrap_permission_code IS DISTINCT FROM code);

            CREATE OR REPLACE FUNCTION app_current_user_permissions(p_building_id BIGINT DEFAULT NULL)
            RETURNS SETOF TEXT LANGUAGE sql STABLE AS $$
              WITH live_user AS (
                SELECT u.id FROM users u
                 WHERE u.id = app_current_user_id() AND u.is_active AND NOT u.is_deleted
              ),
              membership AS (
                SELECT m.id, m.organization_id
                  FROM organization_memberships m
                  JOIN organizations o ON o.id = m.organization_id
                  JOIN live_user lu ON lu.id = m.user_id
                 WHERE m.organization_id = app_current_organization_id()
                   AND m.status = 'active' AND m.is_active AND NOT m.is_deleted
                   AND o.is_active AND NOT o.is_deleted
              ),
              held_roles AS (
                SELECT pur.role_id FROM platform_user_roles pur
                  JOIN live_user lu ON lu.id = pur.user_id
                 WHERE pur.is_active AND NOT pur.is_deleted
                UNION
                SELECT mr.role_id FROM membership_roles mr
                  JOIN membership m ON m.id = mr.membership_id
                 WHERE mr.is_active AND NOT mr.is_deleted
                UNION
                SELECT bmr.role_id FROM building_membership_roles bmr
                  JOIN building_memberships bm ON bm.id = bmr.building_membership_id
                  JOIN membership m ON m.id = bm.organization_membership_id
                 WHERE bm.building_id = p_building_id
                   AND bm.status = 'active' AND bm.is_active AND NOT bm.is_deleted
                   AND bm.valid_from <= now() AND (bm.valid_to IS NULL OR bm.valid_to > now())
                   AND bmr.is_active AND NOT bmr.is_deleted
                   AND organization_can_access_building(m.organization_id, p_building_id)
              ),
              held AS (
                SELECT DISTINCT p.code::TEXT AS code
                  FROM held_roles h
                  JOIN roles r ON r.id = h.role_id AND r.is_active AND NOT r.is_deleted
                  JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active AND NOT rp.is_deleted
                  JOIN permissions p ON p.id = rp.permission_id AND p.is_active AND NOT p.is_deleted
              )
              SELECT code FROM held
              UNION
              SELECT p.code::TEXT
                FROM permissions p
                JOIN organizations o ON o.id = app_current_organization_id() AND NOT o.is_deleted
               WHERE p.is_active AND NOT p.is_deleted
                 AND p.bootstrap_permission_code IN (SELECT code FROM held)
                 AND NOT EXISTS (
                   SELECT 1
                     FROM organization_memberships m
                     JOIN membership_roles mr ON mr.membership_id = m.id AND mr.is_active AND NOT mr.is_deleted
                     JOIN roles r ON r.id = mr.role_id AND r.is_active AND NOT r.is_deleted
                     JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active AND NOT rp.is_deleted
                    WHERE m.organization_id = o.id
                      AND m.status IN ('invited', 'active') AND NOT m.is_deleted
                      AND rp.permission_id = p.id
                 )
            $$;
            SELECT adopt_integrity_lookup('app_current_user_permissions(bigint)');

            UPDATE permissions SET bootstrap_permission_code = 'organization.create'
             WHERE code IN ('membership.invite', 'membership.assign_role');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_user_permissions(p_building_id BIGINT DEFAULT NULL)
            RETURNS SETOF TEXT LANGUAGE sql STABLE AS $$
              WITH live_user AS (
                SELECT u.id FROM users u
                 WHERE u.id = app_current_user_id() AND u.is_active AND NOT u.is_deleted
              ),
              membership AS (
                SELECT m.id, m.organization_id
                  FROM organization_memberships m
                  JOIN organizations o ON o.id = m.organization_id
                  JOIN live_user lu ON lu.id = m.user_id
                 WHERE m.organization_id = app_current_organization_id()
                   AND m.status = 'active' AND m.is_active AND NOT m.is_deleted
                   AND o.is_active AND NOT o.is_deleted
              ),
              held_roles AS (
                SELECT pur.role_id FROM platform_user_roles pur
                  JOIN live_user lu ON lu.id = pur.user_id
                 WHERE pur.is_active AND NOT pur.is_deleted
                UNION
                SELECT mr.role_id FROM membership_roles mr
                  JOIN membership m ON m.id = mr.membership_id
                 WHERE mr.is_active AND NOT mr.is_deleted
                UNION
                SELECT bmr.role_id FROM building_membership_roles bmr
                  JOIN building_memberships bm ON bm.id = bmr.building_membership_id
                  JOIN membership m ON m.id = bm.organization_membership_id
                 WHERE bm.building_id = p_building_id
                   AND bm.status = 'active' AND bm.is_active AND NOT bm.is_deleted
                   AND bm.valid_from <= now() AND (bm.valid_to IS NULL OR bm.valid_to > now())
                   AND bmr.is_active AND NOT bmr.is_deleted
                   AND organization_can_access_building(m.organization_id, p_building_id)
              )
              SELECT DISTINCT p.code::TEXT
                FROM held_roles h
                JOIN roles r ON r.id = h.role_id AND r.is_active AND NOT r.is_deleted
                JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active AND NOT rp.is_deleted
                JOIN permissions p ON p.id = rp.permission_id AND p.is_active AND NOT p.is_deleted
            $$;
            SELECT adopt_integrity_lookup('app_current_user_permissions(bigint)');

            ALTER TABLE permissions DROP CONSTRAINT IF EXISTS ck_permissions_bootstrap_other,
              DROP COLUMN IF EXISTS bootstrap_permission_code;
            SQL);
    }
};
