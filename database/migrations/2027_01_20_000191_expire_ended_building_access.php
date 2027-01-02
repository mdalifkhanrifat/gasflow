<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Access to a building ends by itself (Phase 10F, design V7.83; D71-4).
 * After its last day a grant gave no access any more, but it stayed active
 * and its grantee's people stayed placed in the building: a later grant
 * brought their roles back without anybody placing them (V7.35).
 *
 * expire_building_access_grants(): every active grant whose last day has
 * passed, in every organization, becomes expired; returns how many. V7.35
 * then ends the placements. The day is the one row-level security counts
 * by, so nothing ends before the access does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- That an access ended on its last day is a fact, not somebody's decision: nobody needs a permission to write it.
            CREATE OR REPLACE TRIGGER trg_building_access_grants_perm_building_access_revoke BEFORE UPDATE ON building_access_grants
            FOR EACH ROW WHEN (NOT (OLD.status = 'active' AND NEW.status = 'expired' AND OLD.valid_to < CURRENT_DATE
              AND NEW.valid_to = OLD.valid_to AND NEW.is_deleted = OLD.is_deleted))
            EXECUTE FUNCTION lifecycle_guard_permission('building_access.revoke', '', '');

            GRANT UPDATE (status) ON building_access_grants TO gasflow_integrity;

            CREATE OR REPLACE FUNCTION expire_building_access_grants() RETURNS INTEGER LANGUAGE plpgsql AS $$
            DECLARE
              expired INTEGER;
            BEGIN
              UPDATE building_access_grants SET status = 'expired' WHERE status = 'active' AND NOT is_deleted AND valid_to < CURRENT_DATE;
              GET DIAGNOSTICS expired = ROW_COUNT;
              RETURN expired;
            END; $$;
            REVOKE EXECUTE ON FUNCTION expire_building_access_grants() FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION expire_building_access_grants() TO gasflow_app;
            SELECT adopt_integrity_task('expire_building_access_grants()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION expire_building_access_grants();
            REVOKE UPDATE (status) ON building_access_grants FROM gasflow_integrity;
            CREATE OR REPLACE TRIGGER trg_building_access_grants_perm_building_access_revoke BEFORE UPDATE ON building_access_grants
            FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_permission('building_access.revoke', '', '');
            SQL);
    }
};
