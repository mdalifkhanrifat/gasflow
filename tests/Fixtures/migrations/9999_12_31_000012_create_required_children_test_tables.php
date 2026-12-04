<?php

use App\Enums\Lifecycle\RecordClass;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only tables for the generic required-children rule (loaded by
 * RefreshPostgresDatabase, never in production): a bundle becomes ready
 * only with at least one included part.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_bundles (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              name TEXT NOT NULL
            );
            CREATE TABLE lifecycle_test_bundle_parts (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              bundle_id BIGINT NOT NULL REFERENCES lifecycle_test_bundles(id),
              included BOOLEAN NOT NULL DEFAULT TRUE,
              note TEXT
            );
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_bundles, lifecycle_test_bundle_parts TO gasflow_app;
            SQL);

        LifecycleSchema::attach('lifecycle_test_bundles', module: 'testing', class: RecordClass::Workflow, defaultStatus: 'draft');
        LifecycleSchema::attach('lifecycle_test_bundle_parts', module: 'testing', class: RecordClass::Master);

        DB::unprepared(<<<'SQL'
            INSERT INTO status_definitions(entity_name, code, label, tone, implies_active, is_initial, is_terminal, sort_order)
            VALUES ('lifecycle_test_bundles', 'draft',    'Draft',    'neutral', NULL, true,  false, 10),
                   ('lifecycle_test_bundles', 'ready',    'Ready',    'success', NULL, true,  false, 20),
                   ('lifecycle_test_bundles', 'archived', 'Archived', 'muted',   NULL, false, true,  30);
            SQL);

        LifecycleSchema::requireChildren('lifecycle_test_bundles', child: 'lifecycle_test_bundle_parts',
            foreignKey: 'bundle_id', whenStatuses: ['ready'], childFlag: 'included', name: 'parts');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_bundle_parts, lifecycle_test_bundles;
            DELETE FROM status_definitions WHERE entity_name = 'lifecycle_test_bundles';
            DELETE FROM lifecycle_entities WHERE entity_name IN ('lifecycle_test_bundles', 'lifecycle_test_bundle_parts');
            SQL);
    }
};
