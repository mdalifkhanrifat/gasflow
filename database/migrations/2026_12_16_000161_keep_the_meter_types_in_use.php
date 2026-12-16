<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meter types the system relies on stay (owner decision in Phase 7B, design
 * V7.53). Measured before: the platform switched off and deleted the meter
 * type main, which reconciliation, the metered charges and the supply change
 * readings name in code, and deleted a type its meters still use.
 *
 * - Generic rule lifecycle_retain_rows(table, name, key column, keys)
 *   (LifecycleSchema::retainRows()): the named rows are never switched off
 *   (is_active, by status too), deleted or given another key. Only the
 *   maintenance override passes.
 * - Generic rule lifecycle_refuse_hiding_with_children_by_key(parent, name,
 *   child, column, parent key[, child statuses])
 *   (LifecycleSchema::refuseHidingWithChildren(..., parentKey:)): as
 *   V7.46, for a parent whose children point at another key than id.
 * - Their triggers sort after the permission rule (trg_<table>_retain_<name>,
 *   trg_<parent>_used_by_<name>): a caller without the permission hears that
 *   first.
 * - On meter types: main is retained; a type with live meters is not deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_retained_rows() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              key_column TEXT := TG_ARGV[0];
              kept TEXT[] := string_to_array(TG_ARGV[1], ',');
              key_value TEXT := to_jsonb(OLD) ->> key_column;
            BEGIN
              IF lifecycle_override_active() OR NOT key_value = ANY (kept) THEN
                RETURN NEW;
              END IF;
              IF (to_jsonb(NEW) ->> key_column) IS DISTINCT FROM key_value
                 OR (NEW.is_deleted AND NOT OLD.is_deleted)
                 OR (OLD.is_active AND NOT NEW.is_active) THEN
                RAISE EXCEPTION '% % is kept: the system relies on it, so it is not switched off, deleted or given another %',
                  TG_TABLE_NAME, key_value, key_column
                  USING HINT = 'Change its name or translations only (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_retain_rows(
              p_table TEXT, p_name TEXT, p_key_column TEXT, p_keys TEXT[]
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_retain_' || p_name;
              missing TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table AND column_name = p_key_column) THEN
                RAISE EXCEPTION 'Column %.% does not exist', p_table, p_key_column;
              END IF;
              IF p_name !~ '^[a-z][a-z0-9_]*$' THEN
                RAISE EXCEPTION 'Rule name "%" must be lower_snake_case', p_name;
              END IF;
              IF COALESCE(cardinality(p_keys), 0) = 0 OR EXISTS (SELECT 1 FROM unnest(p_keys) k WHERE k IS NULL OR k = '' OR k LIKE '%,%') THEN
                RAISE EXCEPTION 'Name at least one row of % to retain, by a key without commas', p_table;
              END IF;
              EXECUTE format('SELECT string_agg(k, '', '') FROM unnest($1) k WHERE NOT EXISTS (SELECT 1 FROM %I t WHERE t.%I::text = k)',
                p_table, p_key_column) INTO missing USING p_keys;
              IF missing IS NOT NULL THEN
                RAISE EXCEPTION 'No row of % has %: %', p_table, p_key_column, missing;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_retained_rows(%L, %L)',
                trigger_name, p_table, p_key_column, array_to_string(p_keys, ',')
              );
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_guard_hiding_with_children_by_key() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              child_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              child_statuses TEXT[] := string_to_array(NULLIF(TG_ARGV[2], ''), ',');   -- NULL: every status
              key_value TEXT := to_jsonb(NEW) ->> TG_ARGV[3];
              blocking BIGINT;
            BEGIN
              IF lifecycle_override_active() OR OLD.is_deleted OR NOT NEW.is_deleted THEN
                RETURN NEW;
              END IF;
              EXECUTE format(
                'SELECT count(*) FROM (SELECT 1 FROM %I WHERE %I::text = $1 AND NOT is_deleted AND ($2 IS NULL OR status = ANY ($2)) FOR SHARE) c',
                child_table, fk_column)
                INTO blocking USING key_value, child_statuses;
              IF blocking > 0 THEN
                RAISE EXCEPTION '% % cannot be deleted: it still has % %', TG_TABLE_NAME, key_value, blocking,
                  child_table || COALESCE(' (' || array_to_string(child_statuses, ' or ') || ')', '')
                  USING HINT = 'Delete or end those records first (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_hiding_with_children_by_key()');

            CREATE OR REPLACE FUNCTION lifecycle_refuse_hiding_with_children_by_key(
              p_parent TEXT, p_name TEXT, p_child TEXT, p_column TEXT, p_parent_key TEXT, p_child_statuses TEXT[] DEFAULT '{}'
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_parent || '_used_by_' || p_name;
            BEGIN
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_column, p_child_statuses, '{}', p_name);
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_parent AND column_name = p_parent_key) THEN
                RAISE EXCEPTION 'Column %.% does not exist', p_parent, p_parent_key;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_child);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE OF is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_hiding_with_children_by_key(%L, %L, %L, %L)',
                trigger_name, p_parent, p_child, p_column, array_to_string(p_child_statuses, ','), p_parent_key
              );
            END; $$;
            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_retain_rows(TEXT, TEXT, TEXT, TEXT[]),
                                       lifecycle_refuse_hiding_with_children_by_key(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[])
              FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);

        LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'code', keys: ['main'], name: 'main');
        LifecycleSchema::refuseHidingWithChildren('meter_type_catalog', child: 'meters', foreignKey: 'meter_type', parentKey: 'code');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_meter_type_catalog_retain_main ON meter_type_catalog;
            DROP TRIGGER IF EXISTS trg_meter_type_catalog_used_by_meters ON meter_type_catalog;
            DROP FUNCTION IF EXISTS lifecycle_refuse_hiding_with_children_by_key(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_hiding_with_children_by_key();
            DROP FUNCTION IF EXISTS lifecycle_retain_rows(TEXT, TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_retained_rows();
            SQL);
    }
};
