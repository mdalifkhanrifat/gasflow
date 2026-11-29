<?php

use App\Enums\Lifecycle\RecordClass;
use App\Enums\Lifecycle\SoftDeletePolicy;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only table for the generic "done by" rule (loaded by
 * RefreshPostgresDatabase, never in production): an approval's approver
 * comes from the request context; its note stays free.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_approvals (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              approved_by BIGINT,
              note TEXT
            );
            SQL);

        LifecycleSchema::attach('lifecycle_test_approvals', module: 'testing', class: RecordClass::Log,
            softDelete: SoftDeletePolicy::Protected);
        LifecycleSchema::actorFromContext('lifecycle_test_approvals', 'approved_by');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_approvals;
            DELETE FROM lifecycle_entities WHERE entity_name = 'lifecycle_test_approvals';
            SQL);
    }
};
