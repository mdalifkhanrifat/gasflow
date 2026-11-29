<?php

use App\Enums\Lifecycle\HardDeletePolicy;
use App\Enums\Lifecycle\RecordClass;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only tables for the generic permission rule (loaded by
 * RefreshPostgresDatabase, never in production): a permit of a building
 * needs a building permission there to be added or removed, and an
 * organization permission to be changed; a note on a permit needs a
 * permission in the permit's building.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_permits (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              building_id BIGINT NOT NULL REFERENCES buildings(id),
              note TEXT
            );
            CREATE TABLE lifecycle_test_permit_notes (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              permit_id BIGINT NOT NULL REFERENCES lifecycle_test_permits(id),
              note TEXT
            );
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_permits, lifecycle_test_permit_notes TO gasflow_app;
            SQL);

        foreach (['lifecycle_test_permits', 'lifecycle_test_permit_notes'] as $table) {
            LifecycleSchema::attach($table, module: 'testing', class: RecordClass::Pivot, hardDelete: HardDeletePolicy::Allowed);
        }
        LifecycleSchema::requirePermission('lifecycle_test_permits', 'building_membership.assign', ['INSERT', 'DELETE'], 'building_id');
        LifecycleSchema::requirePermission('lifecycle_test_permits', 'organization.update', ['UPDATE']);
        LifecycleSchema::requirePermission('lifecycle_test_permit_notes', 'building_membership.view', ['INSERT'], 'permit_id', 'lifecycle_test_permits');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_permit_notes, lifecycle_test_permits;
            DELETE FROM lifecycle_entities WHERE entity_name IN ('lifecycle_test_permits', 'lifecycle_test_permit_notes');
            SQL);
    }
};
