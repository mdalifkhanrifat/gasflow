<?php

use App\Enums\Lifecycle\HardDeletePolicy;
use App\Enums\Lifecycle\RecordClass;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only table for the generic own-row rule (loaded by
 * RefreshPostgresDatabase, never in production): a profile is changed and
 * removed only by the user it belongs to.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_profiles (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              owner_user_id BIGINT NOT NULL REFERENCES users(id),
              note TEXT
            );
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_profiles TO gasflow_app;
            SQL);

        LifecycleSchema::attach('lifecycle_test_profiles', module: 'testing', class: RecordClass::Pivot, hardDelete: HardDeletePolicy::Allowed);
        LifecycleSchema::ownRowOnly('lifecycle_test_profiles', 'owner_user_id', ['UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_profiles;
            DELETE FROM lifecycle_entities WHERE entity_name = 'lifecycle_test_profiles';
            SQL);
    }
};
