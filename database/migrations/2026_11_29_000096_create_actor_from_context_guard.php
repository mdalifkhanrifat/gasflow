<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Done by" columns come from the request context (owner decision D61-3,
 * design V7.29): an audit entry's actor, later an approver or the person who
 * invited or granted. A column under this rule is filled with app.user_id
 * when left empty, and a value naming anyone else (or any value without a
 * user context) is refused, so nobody records a change as someone else's.
 * Clearing it on an update stays possible; only the maintenance override may
 * name another user.
 *
 * lifecycle_actor_from_context(table, column) checks the table and column and
 * creates the trigger trg_<table>_actor_<column> on the generic
 * lifecycle_guard_actor_from_context(). Calling it again replaces the rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_actor_from_context() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              col TEXT := TG_ARGV[0];
              actor BIGINT := app_current_user_id();
              given BIGINT := (to_jsonb(NEW) ->> col)::BIGINT;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND given IS NOT DISTINCT FROM (to_jsonb(OLD) ->> col)::BIGINT THEN
                RETURN NEW;
              END IF;
              IF given IS NULL THEN
                IF TG_OP = 'INSERT' AND actor IS NOT NULL THEN
                  NEW := jsonb_populate_record(NEW, jsonb_build_object(col, actor));
                END IF;
                RETURN NEW;
              END IF;
              IF given IS DISTINCT FROM actor THEN
                RAISE EXCEPTION '% %: % must be the current user (%), not user %', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(to_jsonb(NEW) ->> 'id', '?') END, col, COALESCE(actor::TEXT, 'none'), given
                  USING HINT = 'Leave it empty: it is filled from app.user_id.';
              END IF;
              RETURN NEW;
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_actor_from_context(p_table TEXT, p_column TEXT)
            RETURNS VOID LANGUAGE plpgsql AS $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table
                               AND column_name = p_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_column;
              END IF;
              IF p_column IN ('created_by', 'updated_by') THEN
                RAISE EXCEPTION 'Lifecycle columns are stamped by the lifecycle rules: %', p_column;
              END IF;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_actor_from_context(%L)',
                'trg_' || p_table || '_actor_' || p_column, p_column, p_table, p_column
              );
            END; $$;

            REVOKE EXECUTE ON FUNCTION lifecycle_actor_from_context(TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS lifecycle_actor_from_context(TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_actor_from_context();
            SQL);
    }
};
