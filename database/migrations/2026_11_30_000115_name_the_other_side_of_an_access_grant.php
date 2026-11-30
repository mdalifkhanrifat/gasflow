<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The other side of a building access grant (owner decision D67, design
 * V7.34). Measured before: the owner reads its grant but not the grantee
 * organization, and the grantee not the owner (row-level security hides
 * every other organization), so the grant list could not name either side.
 *
 * access_grant_partner(grant_id): only the other side's public id and name,
 * and only when the context organization is the grant's owner or grantee.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION access_grant_partner(p_grant_id BIGINT)
            RETURNS TABLE (public_id TEXT, name TEXT) LANGUAGE sql STABLE AS $$
              SELECT o.public_id::TEXT, o.name::TEXT
                FROM building_access_grants g
                JOIN organizations o
                  ON o.id = CASE WHEN g.building_owner_organization_id = app_current_organization_id()
                                 THEN g.grantee_organization_id ELSE g.building_owner_organization_id END
               WHERE g.id = p_grant_id
                 AND app_current_user_id() IS NOT NULL
                 AND app_current_organization_id() IN (g.building_owner_organization_id, g.grantee_organization_id)
            $$;
            REVOKE EXECUTE ON FUNCTION access_grant_partner(BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION access_grant_partner(BIGINT) TO gasflow_app;
            SELECT adopt_integrity_lookup('access_grant_partner(bigint)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS access_grant_partner(BIGINT)');
    }
};
