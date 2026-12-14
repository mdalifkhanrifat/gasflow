<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Flats and customers keep their occupancies, and a deleted building gets no
 * flats (design V7.47). Measured before: a flat and a customer with a
 * current occupancy were deleted, a deleted building took new flats and got
 * a deleted flat back.
 *
 * - LifecycleSchema::refuseHidingWithCurrentChildren(): as
 *   refuseHidingWithChildren() (V7.46, whose guard learns an optional
 *   until column), but only children whose last day has not passed block.
 * - LifecycleSchema::refuseChildrenOfHiddenParent(): no visible child under
 *   a hidden parent, new, moved or restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_hiding_with_children() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              child_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              child_statuses TEXT[] := string_to_array(NULLIF(TG_ARGV[2], ''), ',');   -- NULL: every status
              until_column TEXT := TG_ARGV[3];   -- last day of the child; NULL: the child has no dates
              blocking BIGINT;
            BEGIN
              IF lifecycle_override_active() OR OLD.is_deleted OR NOT NEW.is_deleted THEN
                RETURN NEW;
              END IF;
              EXECUTE format(
                'SELECT count(*) FROM (SELECT 1 FROM %I WHERE %I = $1 AND NOT is_deleted AND ($2 IS NULL OR status = ANY ($2)) AND %s FOR SHARE) c',
                child_table, fk_column,
                CASE WHEN until_column IS NULL THEN 'true' ELSE format('(%1$I IS NULL OR %1$I >= CURRENT_DATE)', until_column) END)
                INTO blocking USING NEW.id, child_statuses;
              IF blocking > 0 THEN
                RAISE EXCEPTION '% % cannot be deleted: it still has % %', TG_TABLE_NAME, NEW.id, blocking,
                  child_table || COALESCE(' (' || array_to_string(child_statuses, ' or ') || ')', '')
                    || CASE WHEN until_column IS NULL THEN '' ELSE ' (current or coming)' END
                  USING HINT = 'Delete or end those records first (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_hiding_with_children()');

            CREATE OR REPLACE FUNCTION lifecycle_refuse_hiding_with_current_children(
              p_parent TEXT, p_name TEXT, p_child TEXT, p_column TEXT, p_until_column TEXT
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_parent || '_hide_' || p_name;
            BEGIN
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_column, '{}', '{}', p_name);
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_until_column, '{}', '{}', p_name);
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_child);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE OF is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_hiding_with_children(%L, %L, %L, %L)',
                trigger_name, p_parent, p_child, p_column, '', p_until_column
              );
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_guard_hidden_parent() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              parent_table TEXT := TG_ARGV[0];
              parent_id BIGINT := (to_jsonb(NEW) ->> TG_ARGV[1])::BIGINT;
              parent_hidden BOOLEAN;
            BEGIN
              IF lifecycle_override_active() OR NEW.is_deleted OR parent_id IS NULL THEN
                RETURN NEW;
              END IF;
              -- The lock waits for a deletion of the parent under way, and holds off the next one.
              EXECUTE format('SELECT is_deleted FROM %I WHERE id = $1 FOR SHARE', parent_table) INTO parent_hidden USING parent_id;
              IF parent_hidden THEN
                RAISE EXCEPTION '% cannot be added or restored: % % is deleted', TG_TABLE_NAME, parent_table, parent_id
                  USING HINT = 'Restore the parent first (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_hidden_parent()');

            CREATE OR REPLACE FUNCTION lifecycle_refuse_children_of_hidden_parent(p_table TEXT, p_parent TEXT, p_column TEXT)
            RETURNS VOID LANGUAGE plpgsql AS $$
            BEGIN
              PERFORM lifecycle_assert_status_link(p_table, p_parent, p_column, '{}', '{}', 'hidden_parent');
              PERFORM lifecycle_allow_integrity_lock(p_parent);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF %I, is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_hidden_parent(%L, %L)',
                'trg_' || p_table || '_hidden_parent', p_column, p_table, p_parent, p_column
              );
            END; $$;

            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_refuse_hiding_with_current_children(TEXT, TEXT, TEXT, TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            REVOKE EXECUTE ON FUNCTION lifecycle_refuse_children_of_hidden_parent(TEXT, TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);

        LifecycleSchema::refuseHidingWithCurrentChildren('flats', child: 'flat_occupancies', foreignKey: 'flat_id', untilColumn: 'valid_to');
        LifecycleSchema::refuseHidingWithCurrentChildren('customers', child: 'flat_occupancies', foreignKey: 'customer_id', untilColumn: 'valid_to');
        LifecycleSchema::refuseChildrenOfHiddenParent('flats', parent: 'buildings', foreignKey: 'building_id');
    }

    /**
     * lifecycle_guard_hiding_with_children() stays as it is here: without an
     * until column it does what V7.46 made it do.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_flats_hide_flat_occupancies ON flats;
            DROP TRIGGER IF EXISTS trg_customers_hide_flat_occupancies ON customers;
            DROP TRIGGER IF EXISTS trg_flats_hidden_parent ON flats;
            DROP FUNCTION IF EXISTS lifecycle_refuse_hiding_with_current_children(TEXT, TEXT, TEXT, TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_refuse_children_of_hidden_parent(TEXT, TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_hidden_parent();
            SQL);
    }
};
