<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A building is not deleted while something live hangs on it (design V7.46).
 * Measured before: an organization admin deleted a building with live flats
 * and a grant in force; both stayed behind without it.
 *
 * - Generic rule lifecycle_refuse_hiding_with_children(parent, name, child,
 *   column[, child statuses])
 *   (LifecycleSchema::refuseHidingWithChildren()): a parent is not hidden
 *   (soft-deleted) while it has a visible child, or one in a named status.
 *   The children are counted past row-level security; only the maintenance
 *   override passes.
 * - On buildings: flats, and grants that are pending or active.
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
              blocking BIGINT;
            BEGIN
              IF lifecycle_override_active() OR OLD.is_deleted OR NOT NEW.is_deleted THEN
                RETURN NEW;
              END IF;
              EXECUTE format(
                'SELECT count(*) FROM (SELECT 1 FROM %I WHERE %I = $1 AND NOT is_deleted AND ($2 IS NULL OR status = ANY ($2)) FOR SHARE) c',
                child_table, fk_column)
                INTO blocking USING NEW.id, child_statuses;
              IF blocking > 0 THEN
                RAISE EXCEPTION '% % cannot be deleted: it still has % %', TG_TABLE_NAME, NEW.id, blocking,
                  child_table || COALESCE(' (' || array_to_string(child_statuses, ' or ') || ')', '')
                  USING HINT = 'Delete or end those records first (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_hiding_with_children()');

            CREATE OR REPLACE FUNCTION lifecycle_refuse_hiding_with_children(
              p_parent TEXT, p_name TEXT, p_child TEXT, p_column TEXT, p_child_statuses TEXT[] DEFAULT '{}'
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_parent || '_hide_' || p_name;
            BEGIN
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_column, p_child_statuses, '{}', p_name);
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_child);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE OF is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_hiding_with_children(%L, %L, %L)',
                trigger_name, p_parent, p_child, p_column, array_to_string(p_child_statuses, ',')
              );
            END; $$;
            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_refuse_hiding_with_children(TEXT, TEXT, TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);

        LifecycleSchema::refuseHidingWithChildren('buildings', child: 'flats', foreignKey: 'building_id');
        LifecycleSchema::refuseHidingWithChildren('buildings', child: 'building_access_grants', foreignKey: 'building_id',
            childStatuses: ['pending', 'active'], name: 'grants');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_buildings_hide_flats ON buildings;
            DROP TRIGGER IF EXISTS trg_buildings_hide_grants ON buildings;
            DROP FUNCTION IF EXISTS lifecycle_refuse_hiding_with_children(TEXT, TEXT, TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_hiding_with_children();
            SQL);
    }
};
