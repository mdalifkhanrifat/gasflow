<?php

use App\Enums\Lifecycle\RecordClass;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only tables for the generic feature rule (loaded by
 * RefreshPostgresDatabase, never in production): a supply row of a building
 * needs module.gas_supply to be added or changed; a supply note needs it in
 * the building of its supply row (parent table) to be added. Changing a note
 * copies it to its supply row: a write made by another rule, which the
 * feature rule leaves to that rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE lifecycle_test_supply_rows (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              building_id BIGINT NOT NULL REFERENCES buildings(id),
              note TEXT
            );
            CREATE TABLE lifecycle_test_supply_notes (
              id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
              supply_row_id BIGINT NOT NULL REFERENCES lifecycle_test_supply_rows(id),
              note TEXT
            );
            GRANT SELECT, INSERT, UPDATE, DELETE ON lifecycle_test_supply_rows, lifecycle_test_supply_notes TO gasflow_app;

            CREATE OR REPLACE FUNCTION lifecycle_test_copy_supply_note() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              UPDATE lifecycle_test_supply_rows SET note = NEW.note WHERE id = NEW.supply_row_id;
              RETURN NULL;
            END; $$;
            CREATE TRIGGER trg_lifecycle_test_supply_notes_copy
            AFTER UPDATE OF note ON lifecycle_test_supply_notes
            FOR EACH ROW EXECUTE FUNCTION lifecycle_test_copy_supply_note();
            SQL);

        foreach (['lifecycle_test_supply_rows', 'lifecycle_test_supply_notes'] as $table) {
            LifecycleSchema::attach($table, module: 'testing', class: RecordClass::Master);
        }
        LifecycleSchema::requireFeature('lifecycle_test_supply_rows', 'module.gas_supply', ['INSERT', 'UPDATE']);
        LifecycleSchema::requireFeature('lifecycle_test_supply_notes', 'module.gas_supply', ['INSERT'], 'supply_row_id', 'lifecycle_test_supply_rows');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS lifecycle_test_supply_notes, lifecycle_test_supply_rows;
            DROP FUNCTION IF EXISTS lifecycle_test_copy_supply_note();
            DELETE FROM lifecycle_entities WHERE entity_name IN ('lifecycle_test_supply_rows', 'lifecycle_test_supply_notes');
            SQL);
    }
};
