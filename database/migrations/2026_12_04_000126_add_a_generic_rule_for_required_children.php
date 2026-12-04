<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A parent that needs children (design 08 §2.3c, V7.36, built for D73-2):
 * the fourth generic parent/children status rule, declared with one
 * LifecycleSchema::requireChildren() call and changed by calling it again.
 *
 * lifecycle_guard_required_children() refuses a parent entering one of the
 * given statuses (created in it, or moved into it) while it has no visible
 * child, or none whose flag column is true (a plan version is activated
 * only with an enabled feature; an invoice could need a line). The children
 * are read FOR SHARE as the integrity role, so a hidden or concurrent child
 * cannot decide it. It checks on entering only: keep the children fixed
 * afterwards with freezeWhenParentClosed() where that matters. The
 * maintenance override passes. Trigger trg_<parent>_needs_<name>.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Arguments: child table, foreign key, parent statuses that need it (comma-separated),
            -- boolean column a counted child must have true ('' = every child counts).
            CREATE OR REPLACE FUNCTION lifecycle_guard_required_children() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              child_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              when_statuses TEXT[] := string_to_array(TG_ARGV[2], ',');
              flag_column TEXT := NULLIF(TG_ARGV[3], '');
              found BIGINT;
            BEGIN
              IF lifecycle_override_active() OR NOT NEW.status = ANY (when_statuses) THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND NEW.status IS NOT DISTINCT FROM OLD.status THEN
                RETURN NEW;
              END IF;
              EXECUTE format(
                'SELECT count(*) FROM (SELECT 1 FROM %I WHERE %I = $1 AND NOT is_deleted%s FOR SHARE) c',
                child_table, fk_column, CASE WHEN flag_column IS NULL THEN '' ELSE format(' AND %I', flag_column) END)
                INTO found USING NEW.id;
              IF found = 0 THEN
                RAISE EXCEPTION '% % cannot become %: it has no %', TG_TABLE_NAME, NEW.id, NEW.status,
                  child_table || CASE WHEN flag_column IS NULL THEN '' ELSE ' with ' || flag_column END
                  USING HINT = 'Add one first (or correct it through the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_required_children()');

            CREATE OR REPLACE FUNCTION lifecycle_require_children(
              p_parent TEXT, p_name TEXT, p_child TEXT, p_column TEXT, p_when_statuses TEXT[], p_child_flag TEXT DEFAULT NULL
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_parent || '_needs_' || p_name;
            BEGIN
              IF COALESCE(cardinality(p_when_statuses), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one status of % that needs %', p_parent, p_child;
              END IF;
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_column, '{}', p_when_statuses, p_name);
              IF p_child_flag IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_child
                      AND column_name = p_child_flag AND data_type = 'boolean') THEN
                RAISE EXCEPTION 'Table % has no BOOLEAN column %', p_child, p_child_flag;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_child);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF status ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_required_children(%L, %L, %L, %L)',
                trigger_name, p_parent,
                p_child, p_column, array_to_string(p_when_statuses, ','), COALESCE(p_child_flag, '')
              );
            END; $$;

            REVOKE EXECUTE ON FUNCTION lifecycle_require_children(TEXT, TEXT, TEXT, TEXT, TEXT[], TEXT)
              FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS lifecycle_require_children(TEXT, TEXT, TEXT, TEXT, TEXT[], TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_required_children();
            SQL);
    }
};
