<?php

use App\Enums\Lifecycle\RecordClass;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only tables for the generic permission rule on rows that are hidden
 * instead of deleted (loaded by RefreshPostgresDatabase, never in
 * production): a soft permit needs organization.update to be added, changed
 * or removed; a soft tag needs it only to be removed (a DELETE-only rule).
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
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_soft_permits, lifecycle_test_soft_tags TO gasflow_app;
            SQL);

        foreach (['lifecycle_test_soft_permits', 'lifecycle_test_soft_tags'] as $table) {
            LifecycleSchema::attach($table, module: 'testing', class: RecordClass::Master);
        }
        LifecycleSchema::requirePermission('lifecycle_test_soft_permits', 'organization.update', ['INSERT', 'UPDATE', 'DELETE']);
        LifecycleSchema::requirePermission('lifecycle_test_soft_tags', 'organization.update', ['DELETE']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_soft_permits, lifecycle_test_soft_tags;
            DELETE FROM lifecycle_entities WHERE entity_name IN ('lifecycle_test_soft_permits', 'lifecycle_test_soft_tags');
            SQL);
    }
};
