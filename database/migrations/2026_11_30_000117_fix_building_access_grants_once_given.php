<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A building access grant is fixed once given (owner decision D68-2, design
 * V7.34). Measured before: the building_access.revoke holder brought a
 * revoked or expired grant back to active, moved a grant to another grantee
 * and role, and moved its start back in time.
 *
 * - Enforced transitions: pending -> active / revoked, active -> revoked /
 *   expired; revoked and expired are final (a new grant is a new row).
 * - The building, owner, grantee, access role, start and permissions are
 *   frozen from insert; the end is frozen once the grant is revoked or
 *   expired.
 * - The unique key (building, grantee, role, start) gives way to a
 *   no-overlap rule over pending and active grants of one building, grantee
 *   and role, so a revoked grant is followed by a new one the same day.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'building_access_grants';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('building_access_grants', 'pending', 'active',  'building_access.grant'),
              ('building_access_grants', 'pending', 'revoked', 'building_access.revoke'),
              ('building_access_grants', 'active',  'revoked', 'building_access.revoke'),
              ('building_access_grants', 'active',  'expired', 'building_access.revoke');

            ALTER TABLE building_access_grants
              DROP CONSTRAINT building_access_grants_building_id_grantee_organization_id_acce,
              ADD CONSTRAINT ex_building_access_grants_no_overlap
                EXCLUDE USING gist (
                  building_id WITH =,
                  grantee_organization_id WITH =,
                  access_role WITH =,
                  daterange(valid_from, CASE WHEN valid_to IS NULL THEN NULL ELSE valid_to + 1 END, '[)') WITH &&
                ) WHERE (status IN ('pending', 'active') AND NOT is_deleted);
            SQL);

        LifecycleSchema::freezeColumns('building_access_grants',
            ['building_id', 'building_owner_organization_id', 'grantee_organization_id', 'access_role', 'valid_from', 'permissions'],
            editableStatuses: [], name: 'given');
        LifecycleSchema::freezeColumns('building_access_grants', ['valid_to'], editableStatuses: ['pending', 'active'], name: 'end');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_access_grants_freeze_end ON building_access_grants;
            DROP TRIGGER IF EXISTS trg_building_access_grants_freeze_given ON building_access_grants;
            ALTER TABLE building_access_grants
              DROP CONSTRAINT IF EXISTS ex_building_access_grants_no_overlap,
              ADD CONSTRAINT building_access_grants_building_id_grantee_organization_id_acce
                UNIQUE (building_id, grantee_organization_id, access_role, valid_from);
            DELETE FROM status_transitions WHERE entity_name = 'building_access_grants';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'building_access_grants';
            SQL);
    }
};
