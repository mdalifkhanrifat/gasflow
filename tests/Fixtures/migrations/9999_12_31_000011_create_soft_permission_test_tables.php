<?php

use App\Enums\Lifecycle\RecordClass;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only tables for the generic permission rule on rows that are hidden
 * instead of deleted (loaded by RefreshPostgresDatabase, never in
 * production): a soft permit needs organization.update to be added, changed
 * or removed; a soft tag needs it only to be removed (a DELETE-only rule). A
 * soft mark needs flat.manage and names no building (a building role does not
 * count); a soft label needs it from a role in any building (V7.44).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_soft_permits (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              note TEXT
            );
            CREATE TABLE lifecycle_test_soft_tags (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              note TEXT
            );
            CREATE TABLE lifecycle_test_soft_marks (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              note TEXT
            );
            CREATE TABLE lifecycle_test_soft_labels (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              note TEXT
            );
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_soft_permits, lifecycle_test_soft_tags,
              lifecycle_test_soft_marks, lifecycle_test_soft_labels TO gasflow_app;
            SQL);

        foreach (['lifecycle_test_soft_permits', 'lifecycle_test_soft_tags', 'lifecycle_test_soft_marks', 'lifecycle_test_soft_labels'] as $table) {
            LifecycleSchema::attach($table, module: 'testing', class: RecordClass::Master);
        }
        LifecycleSchema::requirePermission('lifecycle_test_soft_permits', 'organization.update', ['INSERT', 'UPDATE', 'DELETE']);
        LifecycleSchema::requirePermission('lifecycle_test_soft_tags', 'organization.update', ['DELETE']);
        LifecycleSchema::requirePermission('lifecycle_test_soft_marks', 'flat.manage', ['INSERT']);
        LifecycleSchema::requirePermission('lifecycle_test_soft_labels', 'flat.manage', ['INSERT'], LifecycleSchema::ANY_BUILDING);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_soft_permits, lifecycle_test_soft_tags, lifecycle_test_soft_marks, lifecycle_test_soft_labels;
            DELETE FROM lifecycle_entities WHERE entity_name IN ('lifecycle_test_soft_permits', 'lifecycle_test_soft_tags', 'lifecycle_test_soft_marks', 'lifecycle_test_soft_labels');
            SQL);
    }
};
