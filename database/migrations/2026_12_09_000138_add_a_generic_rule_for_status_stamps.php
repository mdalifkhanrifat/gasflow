<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A time column stamped by the database when a row reaches a status (owner
 * decision D75-1, design V7.40): a subscription's cancelled_at and ended_at
 * are filled when it is cancelled or expires, so no caller has to remember
 * them and none can leave them empty.
 *
 * lifecycle_stamp_when_status(table, column, statuses[]) checks the table,
 * column and statuses and creates trg_<table>_stamp_<column> on the generic
 * lifecycle_guard_stamp_when_status(): on INSERT, or on an UPDATE that
 * changes the status, into one of the statuses, an empty column gets now().
 * A value the caller gives is kept (pair it with writeOnce() to fix it).
 * Calling it again replaces the rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_stamp_when_status() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              col TEXT := TG_ARGV[0];
              statuses TEXT[] := TG_ARGV[1]::TEXT[];
            BEGIN
              IF NOT (NEW.status = ANY (statuses)) THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND NEW.status IS NOT DISTINCT FROM OLD.status THEN
                RETURN NEW;
              END IF;
              IF to_jsonb(NEW) ->> col IS NULL THEN
                NEW := jsonb_populate_record(NEW, jsonb_build_object(col, now()));
              END IF;
              RETURN NEW;
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_stamp_when_status(p_table TEXT, p_column TEXT, p_statuses TEXT[])
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              unknown TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table AND column_name = p_column
                               AND data_type IN ('timestamp with time zone', 'date')) THEN
                RAISE EXCEPTION 'Table % has no TIMESTAMPTZ or DATE column %', p_table, p_column;
              END IF;
              IF p_column IN ('created_at', 'updated_at', 'deleted_at') THEN
                RAISE EXCEPTION 'Lifecycle columns are stamped by the lifecycle rules: %', p_column;
              END IF;
              IF COALESCE(cardinality(p_statuses), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one status for the stamp of %.%', p_table, p_column;
              END IF;
              SELECT s INTO unknown FROM unnest(p_statuses) s
               WHERE NOT EXISTS (SELECT 1 FROM status_definitions d WHERE d.entity_name = p_table AND d.code = s)
               LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'Status % is not defined for %', unknown, p_table;
              END IF;
              IF length('trg_' || p_table || '_stamp_' || p_column) > 63 THEN
                RAISE EXCEPTION 'Trigger name for %.% is longer than 63 characters', p_table, p_column;
              END IF;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF status ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_stamp_when_status(%L, %L)',
                'trg_' || p_table || '_stamp_' || p_column, p_table, p_column, p_statuses::TEXT
              );
            END; $$;

            REVOKE EXECUTE ON FUNCTION lifecycle_stamp_when_status(TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS lifecycle_stamp_when_status(TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_stamp_when_status();
            SQL);
    }
};
