<?php

use App\Enums\Lifecycle\RecordClass;
use App\Enums\Lifecycle\SoftDeletePolicy;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only table for the generic own-transition rule (loaded by
 * RefreshPostgresDatabase, never in production): an offer is changed only
 * with organization.update, but its own user accepts it (offered ->
 * accepted, with accepted_at) without that permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_offers (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              user_id BIGINT NOT NULL REFERENCES users(id),
              note TEXT,
              accepted_at TIMESTAMPTZ
            );
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_offers TO gasflow_app;
            SQL);

        LifecycleSchema::attach('lifecycle_test_offers', module: 'testing', class: RecordClass::Workflow,
            softDelete: SoftDeletePolicy::Protected, defaultStatus: 'offered');

        DB::unprepared(<<<'SQL'
            INSERT INTO status_definitions(entity_name, code, label, tone, implies_active, is_initial, is_terminal, sort_order)
            VALUES ('lifecycle_test_offers', 'offered',  'Offered',  'info',    NULL, true,  false, 10),
                   ('lifecycle_test_offers', 'accepted', 'Accepted', 'success', NULL, false, false, 20),
                   ('lifecycle_test_offers', 'declined', 'Declined', 'muted',   NULL, false, true,  30);
            INSERT INTO status_transitions(entity_name, from_code, to_code)
            VALUES ('lifecycle_test_offers', 'offered', 'accepted'),
                   ('lifecycle_test_offers', 'offered', 'declined');
            SQL);

        LifecycleSchema::requirePermission('lifecycle_test_offers', 'organization.update', ['UPDATE']);
        LifecycleSchema::ownTransition('lifecycle_test_offers', 'user_id', from: 'offered', to: 'accepted', columns: ['accepted_at']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_offers;
            DELETE FROM status_transitions WHERE entity_name = 'lifecycle_test_offers';
            DELETE FROM status_definitions WHERE entity_name = 'lifecycle_test_offers';
            DELETE FROM lifecycle_entities WHERE entity_name = 'lifecycle_test_offers';
            SQL);
    }
};
