<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who a placed meter is billed to, over time (Phase 7D, design V7.55).
 * Measured before (doc/plan/probe-7d.sql): a handover ran outside its
 * occupancy or placement, stayed open after either ended, sat on a
 * cancelled occupancy, billed an authorized contact, and had its first day,
 * opening reading, end and billing responsibility rewritten.
 *
 * - Generic rule lifecycle_require_dates_within_parent(table, name, parent,
 *   column, from, until, parent from, parent until[, parent open statuses,
 *   child statuses]) (LifecycleSchema::requireDatesWithinParent()): a dated
 *   row lies inside the days of its parent, checked from both sides, so the
 *   children end before their parent does.
 * - A handover lies inside its occupancy and its placement. While the
 *   occupancy is active it may stay open past the last day planned for the
 *   occupancy: that day is only known to be right once it is ended.
 * - It is billed to an owner or tenant, keeps its first day, opening reading
 *   and responsibility, and gets its last day and closing reading once.
 * - One entered by mistake is cancelled for good (owner, 2026-12-26), unless
 *   a reading or invoice uses it; it then frees its days, and its readings
 *   no longer count. An occupancy with a handover is not cancelled.
 */
return new class extends Migration
{
    private const array OPEN_READINGS = ['draft', 'submitted', 'correction_requested', 'approved'];

    private const array OPEN_INVOICES = ['draft', 'approved', 'issued', 'partially_paid', 'paid', 'overdue', 'written_off'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_dates_within_parent() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              parent_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              from_column TEXT := TG_ARGV[2];
              until_column TEXT := TG_ARGV[3];
              open_statuses TEXT[] := string_to_array(TG_ARGV[6], ',');
              child_statuses TEXT[] := string_to_array(TG_ARGV[7], ',');
              parent_id BIGINT := (to_jsonb(NEW) ->> fk_column)::BIGINT;
              row_from DATE := (to_jsonb(NEW) ->> from_column)::DATE;
              row_until DATE := (to_jsonb(NEW) ->> until_column)::DATE;
              parent_from DATE;
              parent_until DATE;
              parent_status TEXT;
            BEGIN
              IF lifecycle_override_active() OR parent_id IS NULL
                 OR NOT ('*' = ANY (child_statuses) OR NEW.status = ANY (child_statuses)) THEN
                RETURN NEW;
              END IF;
              -- The lock keeps the parent's days until this row is written.
              EXECUTE format('SELECT %I, %I, status FROM %I WHERE id = $1 FOR SHARE', TG_ARGV[4], TG_ARGV[5], parent_table)
                INTO parent_from, parent_until, parent_status USING parent_id;
              -- A missing parent is reported by its foreign key.
              IF parent_from IS NULL THEN
                RETURN NEW;
              END IF;
              IF row_from < parent_from OR row_from > parent_until OR row_until > parent_until
                 OR (row_until IS NULL AND parent_until IS NOT NULL AND NOT parent_status = ANY (open_statuses)) THEN
                RAISE EXCEPTION '% from % to % does not lie within % % (% to %)', TG_TABLE_NAME, row_from, COALESCE(row_until::TEXT, 'open'),
                  parent_table, parent_id, parent_from, COALESCE(parent_until::TEXT, 'open')
                  USING HINT = 'Choose days inside the parent''s (or correct it through the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_dates_within_parent()');

            CREATE OR REPLACE FUNCTION lifecycle_guard_dates_cover_children() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              child_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              child_statuses TEXT[] := string_to_array(TG_ARGV[7], ',');
              row_from DATE := (to_jsonb(NEW) ->> TG_ARGV[4])::DATE;
              row_until DATE := (to_jsonb(NEW) ->> TG_ARGV[5])::DATE;
              may_stay_open BOOLEAN := NEW.status = ANY (string_to_array(TG_ARGV[6], ','));
              outside BIGINT;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              EXECUTE format(
                'SELECT count(*) FROM %I WHERE %I = $1 AND NOT is_deleted AND (''*'' = ANY ($2) OR status = ANY ($2))
                   AND (%I < $3 OR %I > $4 OR %I > $4 OR (%I IS NULL AND $4 IS NOT NULL AND NOT $5))',
                child_table, fk_column, TG_ARGV[2], TG_ARGV[2], TG_ARGV[3], TG_ARGV[3])
                INTO outside USING NEW.id, child_statuses, row_from, row_until, may_stay_open;
              IF outside > 0 THEN
                RAISE EXCEPTION '% % cannot run from % to %: % of its % would lie outside', TG_TABLE_NAME, NEW.id, row_from,
                  COALESCE(row_until::TEXT, 'open'), outside, child_table
                  USING HINT = 'End those records first (or correct them through the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_dates_cover_children()');

            CREATE OR REPLACE FUNCTION lifecycle_require_dates_within_parent(
              p_table TEXT, p_name TEXT, p_parent TEXT, p_column TEXT, p_from_column TEXT, p_until_column TEXT,
              p_parent_from_column TEXT, p_parent_until_column TEXT,
              p_parent_open_statuses TEXT[] DEFAULT '{}', p_child_statuses TEXT[] DEFAULT '{}'
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              child_trigger TEXT := 'trg_' || p_table || '_within_' || p_name;
              parent_trigger TEXT := 'trg_' || p_parent || '_covers_' || p_table;
              open_statuses TEXT := array_to_string(COALESCE(p_parent_open_statuses, '{}'), ',');
              child_statuses TEXT := CASE WHEN COALESCE(cardinality(p_child_statuses), 0) = 0 THEN '*' ELSE array_to_string(p_child_statuses, ',') END;
              c TEXT;
            BEGIN
              PERFORM lifecycle_assert_status_link(p_table, p_parent, p_column, COALESCE(p_child_statuses, '{}'), COALESCE(p_parent_open_statuses, '{}'), p_name);
              FOREACH c IN ARRAY ARRAY[p_from_column, p_until_column] LOOP
                PERFORM lifecycle_assert_status_link(p_table, p_table, c, '{}', '{}', p_name);
              END LOOP;
              FOREACH c IN ARRAY ARRAY[p_parent_from_column, p_parent_until_column] LOOP
                PERFORM lifecycle_assert_status_link(p_parent, p_parent, c, '{}', '{}', p_name);
              END LOOP;
              IF greatest(length(child_trigger), length(parent_trigger)) > 63 THEN
                RAISE EXCEPTION 'Trigger name % or % is longer than 63 characters', child_trigger, parent_trigger;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_parent);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF status, %I, %I, %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_dates_within_parent(%L, %L, %L, %L, %L, %L, %L, %L)',
                child_trigger, p_column, p_from_column, p_until_column, p_table,
                p_parent, p_column, p_from_column, p_until_column, p_parent_from_column, p_parent_until_column, open_statuses, child_statuses);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE OF status, %I, %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_dates_cover_children(%L, %L, %L, %L, %L, %L, %L, %L)',
                parent_trigger, p_parent_from_column, p_parent_until_column, p_parent,
                p_table, p_column, p_from_column, p_until_column, p_parent_from_column, p_parent_until_column, open_statuses, child_statuses);
            END; $$;
            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_require_dates_within_parent(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[], TEXT[])
              FROM PUBLIC, gasflow_app, gasflow_maintenance;

            INSERT INTO status_definitions(entity_name, code, label, tone, implies_active, is_initial, is_terminal, sort_order, translations) VALUES
              ('meter_occupancy_assignments', 'active',    'Active',    'success', TRUE,  TRUE,  FALSE, 10, '{"bn": {"label": "সক্রিয়"}}'),
              ('meter_occupancy_assignments', 'cancelled', 'Cancelled', 'danger',  FALSE, FALSE, TRUE,  20, '{"bn": {"label": "বাতিল"}}');
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'meter_occupancy_assignments';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('meter_occupancy_assignments', 'active', 'cancelled', 'meter.manage');

            -- A cancelled handover frees its days.
            ALTER TABLE meter_occupancy_assignments DROP CONSTRAINT ex_meter_occupancy_responsibility_no_overlap;
            ALTER TABLE meter_occupancy_assignments
              ADD CONSTRAINT ex_meter_occupancy_responsibility_no_overlap
                EXCLUDE USING gist (
                  meter_assignment_id WITH =,
                  daterange(valid_from, COALESCE(valid_to, 'infinity'::date), '[]') WITH &&
                ) WHERE (is_billing_responsible AND status <> 'cancelled');

            -- Same arguments as before (V7.18); readings of a cancelled handover do not count.
            CREATE OR REPLACE FUNCTION meter_reading_points(p_meter_id BIGINT)
            RETURNS TABLE(point_on DATE, reading NUMERIC) LANGUAGE sql STABLE AS $$
              SELECT DISTINCT ON (p.point_on) p.point_on, p.reading FROM (
                SELECT sc.effective_on AS point_on, r.reading, 1 AS priority
                  FROM supply_change_readings r JOIN supply_changes sc ON sc.id = r.supply_change_id
                  WHERE r.meter_id = p_meter_id AND sc.status = 'verified'
                UNION ALL
                SELECT (mr.reading_taken_at AT TIME ZONE b.timezone)::date + 1, mr.current_reading, 2
                  FROM meter_readings mr JOIN buildings b ON b.id = mr.building_id
                  WHERE mr.meter_id = p_meter_id AND mr.status IN ('submitted','approved')
                UNION ALL
                SELECT moa.valid_from, moa.opening_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.status <> 'cancelled'
                UNION ALL
                SELECT moa.valid_to + 1, moa.closing_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.status <> 'cancelled' AND moa.valid_to IS NOT NULL AND moa.closing_reading IS NOT NULL
                UNION ALL
                SELECT ma.valid_from, ma.opening_reading, 4
                  FROM meter_assignments ma WHERE ma.meter_id = p_meter_id AND ma.opening_reading IS NOT NULL
                UNION ALL
                SELECT m.installed_at, m.initial_reading, 5
                  FROM meters m WHERE m.id = p_meter_id AND m.installed_at IS NOT NULL
              ) p
              ORDER BY p.point_on, p.priority
            $$;
            SQL);

        $table = 'meter_occupancy_assignments';

        LifecycleSchema::requireDatesWithinParent($table, parent: 'flat_occupancies', foreignKey: 'flat_occupancy_id',
            from: 'valid_from', until: 'valid_to', parentFrom: 'valid_from', parentUntil: 'valid_to', name: 'occupancy',
            parentOpenStatuses: ['active'], childStatuses: ['active']);
        LifecycleSchema::requireDatesWithinParent($table, parent: 'meter_assignments', foreignKey: 'meter_assignment_id',
            from: 'valid_from', until: 'valid_to', parentFrom: 'valid_from', parentUntil: 'valid_to', name: 'placement',
            childStatuses: ['active']);

        LifecycleSchema::requireParentStatus($table, parent: 'flat_occupancies', foreignKey: 'flat_occupancy_id',
            parentStatuses: ['active', 'ended'], whenStatuses: ['active'], name: 'occupancy');
        LifecycleSchema::requireChildrenStatus('flat_occupancies', child: $table, foreignKey: 'flat_occupancy_id',
            whenStatuses: ['cancelled'], childStatuses: ['cancelled'], name: 'handovers');
        LifecycleSchema::requireParentKind($table, parent: 'flat_occupancies', foreignKey: 'flat_occupancy_id',
            column: 'occupancy_type', kinds: ['owner', 'tenant'], name: 'occupancy');

        foreach (['meter_readings' => [self::OPEN_READINGS, ['rejected', 'superseded']], 'invoices' => [self::OPEN_INVOICES, ['void']]] as $user => [$open, $closed]) {
            LifecycleSchema::requireChildrenStatus($table, child: $user, foreignKey: 'meter_occupancy_assignment_id',
                whenStatuses: ['cancelled'], childStatuses: $closed, name: $user);
            LifecycleSchema::requireParentStatus($user, parent: $table, foreignKey: 'meter_occupancy_assignment_id',
                parentStatuses: ['active'], whenStatuses: $open, name: 'handover');
        }

        LifecycleSchema::freezeColumns($table, ['valid_from', 'opening_reading', 'is_billing_responsible'], editableStatuses: [], name: 'handover');
        LifecycleSchema::writeOnce($table, ['valid_to', 'closing_reading'], name: 'end');
    }

    public function down(): void
    {
        $triggers = [
            'meter_occupancy_assignments' => ['within_occupancy', 'within_placement', 'parent_occupancy', 'kind_occupancy',
                'children_meter_readings', 'children_invoices', 'freeze_handover', 'write_once_end'],
            'flat_occupancies' => ['covers_meter_occupancy_assignments', 'children_handovers'],
            'meter_assignments' => ['covers_meter_occupancy_assignments'],
            'meter_readings' => ['parent_handover'],
            'invoices' => ['parent_handover'],
        ];
        foreach ($triggers as $table => $rules) {
            foreach ($rules as $rule) {
                DB::statement(sprintf('drop trigger if exists %s on %s', "trg_{$table}_{$rule}", $table));
            }
        }

        DB::unprepared(<<<'SQL'
            DELETE FROM status_transitions WHERE entity_name = 'meter_occupancy_assignments';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'meter_occupancy_assignments';
            DELETE FROM status_definitions WHERE entity_name = 'meter_occupancy_assignments';
            ALTER TABLE meter_occupancy_assignments DROP CONSTRAINT ex_meter_occupancy_responsibility_no_overlap;
            ALTER TABLE meter_occupancy_assignments
              ADD CONSTRAINT ex_meter_occupancy_responsibility_no_overlap
                EXCLUDE USING gist (
                  meter_assignment_id WITH =,
                  daterange(valid_from, COALESCE(valid_to, 'infinity'::date), '[]') WITH &&
                ) WHERE (is_billing_responsible);
            DROP FUNCTION IF EXISTS lifecycle_require_dates_within_parent(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[], TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_dates_within_parent();
            DROP FUNCTION IF EXISTS lifecycle_guard_dates_cover_children();
            CREATE OR REPLACE FUNCTION meter_reading_points(p_meter_id BIGINT)
            RETURNS TABLE(point_on DATE, reading NUMERIC) LANGUAGE sql STABLE AS $$
              SELECT DISTINCT ON (p.point_on) p.point_on, p.reading FROM (
                SELECT sc.effective_on AS point_on, r.reading, 1 AS priority
                  FROM supply_change_readings r JOIN supply_changes sc ON sc.id = r.supply_change_id
                  WHERE r.meter_id = p_meter_id AND sc.status = 'verified'
                UNION ALL
                SELECT (mr.reading_taken_at AT TIME ZONE b.timezone)::date + 1, mr.current_reading, 2
                  FROM meter_readings mr JOIN buildings b ON b.id = mr.building_id
                  WHERE mr.meter_id = p_meter_id AND mr.status IN ('submitted','approved')
                UNION ALL
                SELECT moa.valid_from, moa.opening_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id
                UNION ALL
                SELECT moa.valid_to + 1, moa.closing_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.valid_to IS NOT NULL AND moa.closing_reading IS NOT NULL
                UNION ALL
                SELECT ma.valid_from, ma.opening_reading, 4
                  FROM meter_assignments ma WHERE ma.meter_id = p_meter_id AND ma.opening_reading IS NOT NULL
                UNION ALL
                SELECT m.installed_at, m.initial_reading, 5
                  FROM meters m WHERE m.id = p_meter_id AND m.installed_at IS NOT NULL
              ) p
              ORDER BY p.point_on, p.priority
            $$;
            SQL);
    }
};
