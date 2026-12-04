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
 * permission in the permit's building. A note whose text starts with
 * "copy:" is copied into its permit by a trigger (a write made by a rule).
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

            CREATE OR REPLACE FUNCTION lifecycle_test_copy_note() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.note LIKE 'copy:%' THEN
                UPDATE lifecycle_test_permits SET note = NEW.note WHERE id = NEW.permit_id;
              END IF;
              RETURN NULL;
            END; $$;
            CREATE TRIGGER trg_lifecycle_test_permit_notes_copy AFTER INSERT ON lifecycle_test_permit_notes
              FOR EACH ROW EXECUTE FUNCTION lifecycle_test_copy_note();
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
            DROP FUNCTION IF EXISTS lifecycle_test_copy_note();
            DELETE FROM lifecycle_entities WHERE entity_name IN ('lifecycle_test_permits', 'lifecycle_test_permit_notes');
            SQL);
    }
};
