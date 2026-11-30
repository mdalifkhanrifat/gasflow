<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who granted, and to whom (owner decisions D68-3 and D68-4, design V7.34).
 * Measured before: granted_by of grants and building memberships took any
 * user, or none, and an owner granted its own building to itself.
 *
 * - granted_by of building_access_grants and building_memberships comes
 *   from the request (actorFromContext), as invited_by (D65-6).
 * - A grant goes to another organization than the building's owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE building_access_grants
              ADD CONSTRAINT ck_building_access_grants_other_grantee
                CHECK (grantee_organization_id <> building_owner_organization_id)
            SQL);

        LifecycleSchema::actorFromContext('building_access_grants', 'granted_by');
        LifecycleSchema::actorFromContext('building_memberships', 'granted_by');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_memberships_actor_granted_by ON building_memberships;
            DROP TRIGGER IF EXISTS trg_building_access_grants_actor_granted_by ON building_access_grants;
            ALTER TABLE building_access_grants DROP CONSTRAINT IF EXISTS ck_building_access_grants_other_grantee;
            SQL);
    }
};
