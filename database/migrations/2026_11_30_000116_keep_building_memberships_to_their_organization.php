<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each organization's own people (owner decision D68-1, design V7.34).
 * Measured before: building memberships were visible and writable by every
 * organization that may access the building, so a grantee's admin revoked
 * the owner's building manager and removed the manager's role, a grantee's
 * building manager suspended them, and the owner's admin placed, revoked and
 * stripped the grantee's staff.
 *
 * A building membership and its roles are seen and written only in the
 * context of the organization of its membership (and only in a building that
 * organization may access).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS building_memberships_scope ON building_memberships;
            CREATE POLICY building_memberships_scope ON building_memberships
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = building_memberships.building_id)
                 AND EXISTS (SELECT 1 FROM organization_memberships m
                              WHERE m.id = building_memberships.organization_membership_id
                                AND m.organization_id = app_current_organization_id()));

            DROP POLICY IF EXISTS building_membership_roles_scope ON building_membership_roles;
            CREATE POLICY building_membership_roles_scope ON building_membership_roles
              USING (EXISTS (SELECT 1 FROM building_memberships bm
                               JOIN organization_memberships m ON m.id = bm.organization_membership_id
                              WHERE bm.id = building_membership_roles.building_membership_id
                                AND m.organization_id = app_current_organization_id()));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS building_memberships_scope ON building_memberships;
            CREATE POLICY building_memberships_scope ON building_memberships
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = building_memberships.building_id));

            DROP POLICY IF EXISTS building_membership_roles_scope ON building_membership_roles;
            CREATE POLICY building_membership_roles_scope ON building_membership_roles
              USING (EXISTS (SELECT 1 FROM building_memberships bm WHERE bm.id = building_membership_roles.building_membership_id))
              WITH CHECK (EXISTS (SELECT 1 FROM building_memberships bm
                                  JOIN organization_memberships m ON m.id = bm.organization_membership_id
                                  WHERE bm.id = building_membership_roles.building_membership_id
                                    AND m.organization_id = app_current_organization_id()));
            SQL);
    }
};
