<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meters, where they sit and what happened to them (Phase 7C, design V7.54).
 * Measured before: a new meter took a switched-off type and a deleted
 * building, a deleted flat got a meter, one flat had two meters at once, a
 * meter or flat with a current placement and a meter with readings were
 * deleted, a placement's first day and opening reading were rewritten, a
 * removed or deleted meter was placed again and got events, and a meter
 * went from active to removed with nothing recorded.
 *
 * - Generic rule lifecycle_require_permission_first(table, code, operations
 *   [, building column, parent]) (LifecycleSchema::requirePermission(...,
 *   first: true)): the permission rule of V7.30 under the name
 *   trg_<table>_0_perm_<code>, which sorts before every other rule of the
 *   table, so a caller without the permission always hears that first
 *   (owner, session 60). The metering tables take it.
 * - Generic rule lifecycle_require_parent_status_by_key(table, name, parent,
 *   column, parent key, parent statuses[, child statuses])
 *   (LifecycleSchema::requireParentStatus(..., parentKey:)): as V7.20, for a
 *   parent the row names by another key than id (trigger
 *   trg_<table>_status_of_<name>).
 * - A new meter takes an active type; a flat has one meter at a time (owner,
 *   session 60), as a meter has one place.
 * - Deleted buildings, flats and meters get no new meters, placements or
 *   events; removed and replaced meters no new placements or events.
 * - A building with meters, a meter with readings and a meter or flat with a
 *   current placement are not deleted.
 * - A placement keeps its first day and opening reading; its last day and
 *   closing reading are written once. An event is written once (its approval
 *   follows in 7E) and its recorder is the context user.
 * - A meter moves between active, inactive and faulty, and ends removed or
 *   replaced.
 */
return new class extends Migration
{
    /** The metering tables' permission rules of V7.52 (000160): table => permission, building or parent column, parent table. */
    private const array PERMISSIONS = [
        'meters' => ['meter.manage', 'building_id', null],
        'meter_assignments' => ['meter.manage', 'building_id', null],
        'meter_occupancy_assignments' => ['meter.manage', 'meter_assignment_id', 'meter_assignments'],
        'meter_events' => ['meter.manage', 'meter_id', 'meters'],
        'reading_periods' => ['reading_period.manage', 'building_id', null],
        'meter_readings' => ['reading.submit', 'building_id', null],
        'meter_reading_revisions' => ['meter_reading.revise', 'meter_reading_id', 'meter_readings'],
        'reading_approvals' => ['meter_reading.approve', 'meter_reading_id', 'meter_readings'],
        'meter_reconciliations' => ['reconciliation.review', 'building_id', null],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Same checks as lifecycle_require_permission() (whose arguments never change), under a name that sorts first.
            CREATE OR REPLACE FUNCTION lifecycle_require_permission_first(
              p_table TEXT, p_code TEXT, p_operations TEXT[], p_building_column TEXT DEFAULT NULL, p_parent_table TEXT DEFAULT NULL
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              late_name TEXT := 'trg_' || p_table || '_perm_' || replace(p_code, '.', '_');
              first_name TEXT := 'trg_' || p_table || '_0_perm_' || replace(p_code, '.', '_');
            BEGIN
              IF length(first_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', first_name;
              END IF;
              PERFORM lifecycle_require_permission(p_table, p_code, p_operations, p_building_column, p_parent_table);
              EXECUTE format('DROP TRIGGER IF EXISTS %I ON %I', first_name, p_table);
              EXECUTE format('ALTER TRIGGER %I ON %I RENAME TO %I', late_name, p_table, first_name);
            END; $$;
            REVOKE EXECUTE ON FUNCTION lifecycle_require_permission_first(TEXT, TEXT, TEXT[], TEXT, TEXT)
              FROM PUBLIC, gasflow_app, gasflow_maintenance;

            CREATE OR REPLACE FUNCTION lifecycle_guard_parent_status_by_key() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              parent_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              parent_statuses TEXT[] := string_to_array(TG_ARGV[2], ',');
              child_statuses TEXT[] := string_to_array(TG_ARGV[3], ',');
              parent_key TEXT := TG_ARGV[4];
              key_value TEXT := to_jsonb(NEW) ->> fk_column;
              parent_status TEXT;
            BEGIN
              IF lifecycle_override_active() OR key_value IS NULL THEN
                RETURN NEW;
              END IF;
              IF NOT ('*' = ANY (child_statuses) OR NEW.status = ANY (child_statuses)) THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND NEW.status IS NOT DISTINCT FROM OLD.status
                 AND (to_jsonb(OLD) ->> fk_column) IS NOT DISTINCT FROM key_value THEN
                RETURN NEW;
              END IF;
              -- Read without a row lock: gasflow_integrity may update no catalogue column (IntegrityChecksTest).
              EXECUTE format('SELECT status FROM %I WHERE %I::text = $1', parent_table, parent_key)
                INTO parent_status USING key_value;
              -- A missing parent is reported by its foreign key.
              IF parent_status IS NOT NULL AND NOT parent_status = ANY (parent_statuses) THEN
                RAISE EXCEPTION '% % is %: % in status % needs it to be %',
                  parent_table, key_value, parent_status, TG_TABLE_NAME, NEW.status, array_to_string(parent_statuses, ' or ')
                  USING HINT = 'Choose another, or move the parent on first (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_parent_status_by_key()');

            CREATE OR REPLACE FUNCTION lifecycle_require_parent_status_by_key(
              p_table TEXT, p_name TEXT, p_parent TEXT, p_column TEXT, p_parent_key TEXT,
              p_parent_statuses TEXT[], p_child_statuses TEXT[] DEFAULT '{}'
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_table || '_status_of_' || p_name;
            BEGIN
              IF COALESCE(cardinality(p_parent_statuses), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one status of % that % needs', p_parent, p_table;
              END IF;
              PERFORM lifecycle_assert_status_link(p_table, p_parent, p_column, COALESCE(p_child_statuses, '{}'), p_parent_statuses, p_name);
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_parent AND column_name = p_parent_key) THEN
                RAISE EXCEPTION 'Column %.% does not exist', p_parent, p_parent_key;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF status, %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_parent_status_by_key(%L, %L, %L, %L, %L)',
                trigger_name, p_column, p_table, p_parent, p_column, array_to_string(p_parent_statuses, ','),
                CASE WHEN COALESCE(cardinality(p_child_statuses), 0) = 0 THEN '*' ELSE array_to_string(p_child_statuses, ',') END,
                p_parent_key
              );
            END; $$;
            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_require_parent_status_by_key(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[], TEXT[])
              FROM PUBLIC, gasflow_app, gasflow_maintenance;

            -- One meter per flat at a time (owner, session 60); valid_to is inclusive, as for the meter.
            ALTER TABLE meter_assignments
              ADD CONSTRAINT ex_meter_flat_assignment_no_overlap
                EXCLUDE USING gist (
                  flat_id WITH =,
                  daterange(valid_from, CASE WHEN valid_to IS NULL THEN NULL ELSE valid_to + 1 END, '[)') WITH &&
                ) WHERE (flat_id IS NOT NULL);

            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'meters';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('meters', 'active',   'inactive', 'meter.manage'),
              ('meters', 'inactive', 'active',   'meter.manage'),
              ('meters', 'active',   'faulty',   'meter.manage'),
              ('meters', 'faulty',   'active',   'meter.manage'),
              ('meters', 'active',   'removed',  'meter.manage'),
              ('meters', 'inactive', 'removed',  'meter.manage'),
              ('meters', 'faulty',   'removed',  'meter.manage'),
              ('meters', 'active',   'replaced', 'meter.manage'),
              ('meters', 'inactive', 'replaced', 'meter.manage'),
              ('meters', 'faulty',   'replaced', 'meter.manage');
            SQL);

        foreach (self::PERMISSIONS as $table => [$code, $column, $parent]) {
            LifecycleSchema::requirePermission($table, $code, ['INSERT', 'UPDATE'], $column, $parent, first: true);
        }

        LifecycleSchema::requireParentStatus('meters', parent: 'meter_type_catalog', foreignKey: 'meter_type',
            parentStatuses: ['active'], name: 'meter_type', parentKey: 'code');

        LifecycleSchema::refuseChildrenOfHiddenParent('meters', parent: 'buildings', foreignKey: 'building_id');
        LifecycleSchema::refuseChildrenOfHiddenParent('meter_assignments', parent: 'meters', foreignKey: 'meter_id');
        LifecycleSchema::refuseChildrenOfHiddenParent('meter_assignments', parent: 'flats', foreignKey: 'flat_id');
        LifecycleSchema::refuseChildrenOfHiddenParent('meter_events', parent: 'meters', foreignKey: 'meter_id');

        foreach (['meter_assignments', 'meter_events'] as $child) {
            LifecycleSchema::refuseNewChildrenWhenParentClosed($child, parent: 'meters', foreignKey: 'meter_id',
                closedStatuses: ['removed', 'replaced']);
        }

        LifecycleSchema::refuseHidingWithChildren('buildings', child: 'meters', foreignKey: 'building_id');
        LifecycleSchema::refuseHidingWithChildren('meters', child: 'meter_readings', foreignKey: 'meter_id');
        LifecycleSchema::refuseHidingWithCurrentChildren('meters', child: 'meter_assignments', foreignKey: 'meter_id', untilColumn: 'valid_to');
        LifecycleSchema::refuseHidingWithCurrentChildren('flats', child: 'meter_assignments', foreignKey: 'flat_id', untilColumn: 'valid_to');

        LifecycleSchema::freezeColumns('meter_assignments', ['valid_from', 'opening_reading'], editableStatuses: [], name: 'placement');
        LifecycleSchema::writeOnce('meter_assignments', ['valid_to', 'closing_reading'], name: 'end');
        LifecycleSchema::freezeColumns('meter_events', ['event_type', 'event_at', 'reading_at_event', 'reason', 'evidence_attachment_id', 'recorded_by'],
            editableStatuses: [], name: 'record');
        LifecycleSchema::actorFromContext('meter_events', 'recorded_by');
    }

    public function down(): void
    {
        $triggers = [
            'meters' => ['status_of_meter_type', 'hidden_buildings', 'hide_meter_readings', 'hide_meter_assignments'],
            'meter_assignments' => ['hidden_meters', 'hidden_flats', 'closed_parent_insert', 'freeze_placement', 'write_once_end'],
            'meter_events' => ['hidden_meters', 'closed_parent_insert', 'freeze_record', 'actor_recorded_by'],
            'buildings' => ['hide_meters'],
            'flats' => ['hide_meter_assignments'],
        ];
        foreach ($triggers as $table => $rules) {
            foreach ($rules as $rule) {
                DB::statement(sprintf('drop trigger if exists %s on %s', "trg_{$table}_{$rule}", $table));
            }
        }

        DB::unprepared(<<<'SQL'
            DELETE FROM status_transitions WHERE entity_name = 'meters';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'meters';
            ALTER TABLE meter_assignments DROP CONSTRAINT IF EXISTS ex_meter_flat_assignment_no_overlap;
            DROP FUNCTION IF EXISTS lifecycle_require_parent_status_by_key(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[], TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_parent_status_by_key();
            SQL);

        foreach (self::PERMISSIONS as $table => [$code, $column, $parent]) {
            DB::statement(sprintf('drop trigger if exists %s on %s', "trg_{$table}_0_perm_".str_replace('.', '_', $code), $table));
            LifecycleSchema::requirePermission($table, $code, ['INSERT', 'UPDATE'], $column, $parent);
        }
        DB::statement('DROP FUNCTION IF EXISTS lifecycle_require_permission_first(TEXT, TEXT, TEXT[], TEXT, TEXT)');
    }
};
