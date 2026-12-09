<?php

use App\Enums\Lifecycle\RecordClass;
use App\Enums\Lifecycle\SoftDeletePolicy;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only table for the generic status stamp rule (loaded by
 * RefreshPostgresDatabase, never in production): a ticket's closed_at is
 * stamped when it is closed or dropped, and written once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_tickets (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              closed_at TIMESTAMPTZ,
              closed_on DATE,
              note TEXT
            );
            SQL);

        LifecycleSchema::attach('lifecycle_test_tickets', module: 'testing', class: RecordClass::Workflow,
            softDelete: SoftDeletePolicy::Protected, defaultStatus: 'open');

        DB::unprepared(<<<'SQL'
            INSERT INTO status_definitions(entity_name, code, label, tone, implies_active, is_initial, is_terminal, sort_order)
            VALUES ('lifecycle_test_tickets', 'open',    'Open',    'info',    NULL, true,  false, 10),
                   ('lifecycle_test_tickets', 'closed',  'Closed',  'success', NULL, true,  true,  20),
                   ('lifecycle_test_tickets', 'dropped', 'Dropped', 'muted',   NULL, false, true,  30);
            SQL);

        LifecycleSchema::stampWhenStatus('lifecycle_test_tickets', 'closed_at', ['closed', 'dropped']);
        LifecycleSchema::writeOnce('lifecycle_test_tickets', ['closed_at']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_tickets;
            DELETE FROM status_definitions WHERE entity_name = 'lifecycle_test_tickets';
            DELETE FROM lifecycle_entities WHERE entity_name = 'lifecycle_test_tickets';
            SQL);
    }
};
