<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A grant takes its placements with it (owner decision D71-2, design V7.35).
 * Measured before: a revoked grant left the grantee's building memberships
 * active (their building roles gave nothing), and any later grant to that
 * organization for the building, even with another access role, gave the old
 * roles back without anybody placing those people again. The owner cannot
 * see or end the grantee's placements (D68-1).
 *
 * When a grant leaves pending/active (revoked, expired), its grantee's
 * placements in that building end in the same statement (revoked, valid_to
 * now), unless the organization may still access the building (another
 * running grant). The check runs as gasflow_integrity, which may now change
 * exactly the status and end of a building membership; the write is left to
 * this rule by the permission rule (D72).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT UPDATE (status, valid_to) ON building_memberships TO gasflow_integrity;

            CREATE OR REPLACE FUNCTION end_placements_after_grant() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF organization_can_access_building(NEW.grantee_organization_id, NEW.building_id) THEN
                RETURN NULL;
              END IF;
              UPDATE building_memberships bm
                 SET status = 'revoked',
                     valid_to = LEAST(COALESCE(bm.valid_to, 'infinity'), GREATEST(clock_timestamp(), bm.valid_from + interval '1 microsecond'))
                FROM organization_memberships m
               WHERE m.id = bm.organization_membership_id
                 AND m.organization_id = NEW.grantee_organization_id
                 AND bm.building_id = NEW.building_id
                 AND bm.status <> 'revoked'
                 AND NOT bm.is_deleted;
              RETURN NULL;
            END; $$;
            SELECT adopt_integrity_check('end_placements_after_grant()');

            CREATE OR REPLACE TRIGGER trg_building_access_grants_end_placements
              AFTER UPDATE OF status ON building_access_grants
              FOR EACH ROW WHEN (OLD.status IN ('pending', 'active') AND NEW.status NOT IN ('pending', 'active'))
              EXECUTE FUNCTION end_placements_after_grant();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_access_grants_end_placements ON building_access_grants;
            DROP FUNCTION IF EXISTS end_placements_after_grant();
            REVOKE UPDATE (status, valid_to) ON building_memberships FROM gasflow_integrity;
            SQL);
    }
};
