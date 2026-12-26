<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Monthly readings that can be billed (Phase 7E-1, design V7.56).
 * Measured before (doc/plan/probe-7e.sql): a reading took any consumption,
 * factor and day, a deleted meter and none of the meter's placement; an
 * approved reading, a decision and a revision were rewritten; a period was
 * approved or cancelled over undecided readings; and a rejected or
 * superseded reading blocked reading the meter again.
 *
 * - meter_consumption(previous, current, factor, rollover max): what the
 *   meter measured, also when it started again at 0; NULL when the reading
 *   went down on a meter that does not.
 * - A reading has that consumption at the meter's own factor, is taken from
 *   the first day of its period up to today (the building's day), and names
 *   the placement the meter has on that day. Deleted, removed and replaced
 *   meters get no new reading.
 * - A rejected or superseded reading leaves room for a new one. An approved
 *   one keeps its numbers: it is superseded with a revision that says why
 *   (owner, 2026-12-26). Decisions and revisions are written once; refusing
 *   a reading or sending it back needs a reason.
 * - Who submitted, decided, revised or opened is the context user
 *   (stampActorWhenStatus() now also takes a table with the shared statuses).
 * - A period is approved once every reading is decided, and cancelled only
 *   without live readings.
 *
 * Left to the API (7E-2, 7E-3): who may approve their own reading, the
 * previous reading being the last known one, how late a reading may be
 * taken, which handover it is billed to, and meters left out.
 */
return new class extends Migration
{
    private const array SETTLED = ['rejected', 'superseded'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Same arguments and checks as V7.50; a table without statuses of its own now has the shared ones, as in the other rules.
            CREATE OR REPLACE FUNCTION lifecycle_stamp_actor_when_status(p_table TEXT, p_column TEXT, p_statuses TEXT[])
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              unknown TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table
                               AND column_name = p_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_column;
              END IF;
              IF p_column IN ('created_by', 'updated_by', 'deleted_by') THEN
                RAISE EXCEPTION 'Lifecycle columns are stamped by the lifecycle rules: %', p_column;
              END IF;
              IF COALESCE(cardinality(p_statuses), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one status for the stamp of %.%', p_table, p_column;
              END IF;
              SELECT s INTO unknown FROM unnest(p_statuses) s
               WHERE NOT EXISTS (SELECT 1 FROM status_definitions d WHERE d.entity_name = lifecycle_status_set(p_table) AND d.code = s)
               LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'Status % is not defined for %', unknown, p_table;
              END IF;
              IF length('trg_' || p_table || '_stamp_' || p_column) > 63 THEN
                RAISE EXCEPTION 'Trigger name for %.% is longer than 63 characters', p_table, p_column;
              END IF;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF status, %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_stamp_actor_when_status(%L, %L)',
                'trg_' || p_table || '_stamp_' || p_column, p_column, p_table, p_column, p_statuses::TEXT
              );
            END; $$;

            CREATE OR REPLACE FUNCTION meter_consumption(p_previous NUMERIC, p_current NUMERIC, p_factor NUMERIC, p_rollover_max NUMERIC)
            RETURNS NUMERIC LANGUAGE sql IMMUTABLE AS $$
              SELECT round(p_factor * CASE
                WHEN p_current >= p_previous THEN p_current - p_previous
                WHEN p_previous <= p_rollover_max THEN p_rollover_max - p_previous + p_current
              END, 6)
            $$;

            CREATE OR REPLACE FUNCTION meter_reading_guard_values() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              meter meters%ROWTYPE;
              taken_on DATE;
              today DATE;
              period_from DATE;
              placement BIGINT;
              measured NUMERIC;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              SELECT * INTO meter FROM meters WHERE id = NEW.meter_id AND building_id = NEW.building_id;
              SELECT rp.starts_on, (NEW.reading_taken_at AT TIME ZONE b.timezone)::date, (now() AT TIME ZONE b.timezone)::date
                INTO period_from, taken_on, today
                FROM reading_periods rp JOIN buildings b ON b.id = rp.building_id
                WHERE rp.id = NEW.reading_period_id AND rp.building_id = NEW.building_id;
              -- A missing or foreign meter or period is reported by its foreign key, a negative number by its check.
              IF meter.id IS NULL OR period_from IS NULL
                 OR least(NEW.previous_reading, NEW.current_reading, NEW.consumption) < 0 OR NEW.meter_factor_snapshot <= 0 THEN
                RETURN NEW;
              END IF;

              IF taken_on < period_from OR taken_on > today THEN
                RAISE EXCEPTION 'meter_readings: a reading taken on % does not belong to the period from % (today is %)', taken_on, period_from, today
                  USING HINT = 'Give the day the meter was read.';
              END IF;

              IF NEW.meter_factor_snapshot <> meter.meter_factor THEN
                RAISE EXCEPTION 'meter_readings: factor % is not that of meter % (%)', NEW.meter_factor_snapshot, meter.id, meter.meter_factor;
              END IF;

              measured := meter_consumption(NEW.previous_reading, NEW.current_reading, NEW.meter_factor_snapshot, meter.rollover_max);
              IF measured IS NULL THEN
                RAISE EXCEPTION 'meter_readings: reading % is below the previous % and meter % does not start again at 0',
                  NEW.current_reading, NEW.previous_reading, meter.id
                  USING HINT = 'Check the reading, or give the meter its rollover_max.';
              ELSIF NEW.consumption <> measured THEN
                RAISE EXCEPTION 'meter_readings: consumption % does not follow from % to % at factor % (%)',
                  NEW.consumption, NEW.previous_reading, NEW.current_reading, NEW.meter_factor_snapshot, measured;
              END IF;

              -- A placement of another meter, or a handover without one, is reported by its constraint.
              IF (NEW.meter_assignment_id IS NULL AND NEW.meter_occupancy_assignment_id IS NOT NULL)
                 OR (NEW.meter_assignment_id IS NOT NULL
                     AND NOT EXISTS (SELECT 1 FROM meter_assignments WHERE id = NEW.meter_assignment_id AND meter_id = NEW.meter_id)) THEN
                RETURN NEW;
              END IF;
              SELECT id INTO placement FROM meter_assignments
                WHERE meter_id = NEW.meter_id AND NOT is_deleted AND valid_from <= taken_on AND (valid_to IS NULL OR valid_to >= taken_on);
              IF NEW.meter_assignment_id IS DISTINCT FROM placement THEN
                RAISE EXCEPTION 'meter_readings: meter % has placement % on %, not %', meter.id,
                  COALESCE(placement::TEXT, 'none'), taken_on, COALESCE(NEW.meter_assignment_id::TEXT, 'none')
                  USING HINT = 'Name the placement of the day the meter was read.';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('meter_reading_guard_values()');

            CREATE TRIGGER trg_meter_readings_values
              BEFORE INSERT OR UPDATE OF meter_assignment_id, previous_reading, current_reading, meter_factor_snapshot, consumption, reading_taken_at
              ON meter_readings FOR EACH ROW EXECUTE FUNCTION meter_reading_guard_values();

            DROP INDEX uq_meter_reading_period_occupancy;
            DROP INDEX uq_meter_reading_period_unassigned_meter;
            CREATE UNIQUE INDEX uq_meter_reading_period_occupancy
              ON meter_readings(reading_period_id, meter_occupancy_assignment_id)
              WHERE meter_occupancy_assignment_id IS NOT NULL AND status NOT IN ('rejected', 'superseded');
            CREATE UNIQUE INDEX uq_meter_reading_period_unassigned_meter
              ON meter_readings(reading_period_id, meter_id)
              WHERE meter_occupancy_assignment_id IS NULL AND status NOT IN ('rejected', 'superseded');

            ALTER TABLE reading_periods
              ADD CONSTRAINT ck_reading_periods_locked_at CHECK (locked_at IS NULL OR status = 'locked');
            ALTER TABLE reading_approvals
              ADD CONSTRAINT ck_reading_approvals_reason CHECK (decision = 'approved' OR btrim(COALESCE(reason, '')) <> '');
            ALTER TABLE meter_reading_revisions
              ADD CONSTRAINT ck_meter_reading_revisions_reason CHECK (btrim(reason) <> '');
            SQL);

        LifecycleSchema::refuseChildrenOfHiddenParent('meter_readings', parent: 'meters', foreignKey: 'meter_id');
        LifecycleSchema::refuseNewChildrenWhenParentClosed('meter_readings', parent: 'meters', foreignKey: 'meter_id',
            closedStatuses: ['removed', 'replaced']);

        LifecycleSchema::freezeColumns('meter_readings',
            ['meter_assignment_id', 'meter_occupancy_assignment_id', 'previous_reading', 'current_reading', 'meter_factor_snapshot', 'consumption', 'reading_taken_at'],
            editableStatuses: ['draft', 'submitted', 'correction_requested'], name: 'numbers');
        LifecycleSchema::freezeColumns('meter_readings', ['submitted_by', 'submitted_at'],
            editableStatuses: ['draft', 'correction_requested'], name: 'submission');
        LifecycleSchema::stampActorWhenStatus('meter_readings', 'submitted_by', ['draft', 'submitted']);
        LifecycleSchema::requireChildren('meter_readings', child: 'meter_reading_revisions', foreignKey: 'meter_reading_id',
            whenStatuses: ['superseded'], name: 'revision');

        LifecycleSchema::requireParentStatus('meter_reading_revisions', parent: 'meter_readings', foreignKey: 'meter_reading_id',
            parentStatuses: ['approved', 'superseded'], name: 'reading');
        LifecycleSchema::freezeColumns('meter_reading_revisions',
            ['revision_no', 'previous_reading', 'current_reading', 'consumption', 'reason', 'submitted_by'], editableStatuses: [], name: 'record');
        LifecycleSchema::writeOnce('meter_reading_revisions', ['approved_by', 'approved_at'], name: 'approval');
        LifecycleSchema::stampActorWhenStatus('meter_reading_revisions', 'submitted_by', ['active']);

        LifecycleSchema::freezeColumns('reading_approvals', ['reviewer_user_id', 'decision', 'reason', 'reviewed_at'], editableStatuses: [], name: 'record');
        LifecycleSchema::stampActorWhenStatus('reading_approvals', 'reviewer_user_id', ['active']);

        LifecycleSchema::requireChildrenStatus('reading_periods', child: 'meter_readings', foreignKey: 'reading_period_id',
            whenStatuses: ['approved'], childStatuses: ['approved', ...self::SETTLED], name: 'decided');
        LifecycleSchema::requireChildrenStatus('reading_periods', child: 'meter_readings', foreignKey: 'reading_period_id',
            whenStatuses: ['cancelled'], childStatuses: self::SETTLED, name: 'cancelled');
        LifecycleSchema::stampActorWhenStatus('reading_periods', 'opened_by', ['open']);
        LifecycleSchema::stampWhenStatus('reading_periods', 'locked_at', ['locked']);
        LifecycleSchema::writeOnce('reading_periods', ['opened_by', 'locked_at'], name: 'stamps');
    }

    public function down(): void
    {
        $triggers = [
            'meter_readings' => ['values', 'hidden_meters', 'closed_parent_insert', 'freeze_numbers', 'freeze_submission', 'stamp_submitted_by', 'needs_revision'],
            'meter_reading_revisions' => ['parent_reading', 'freeze_record', 'write_once_approval', 'stamp_submitted_by'],
            'reading_approvals' => ['freeze_record', 'stamp_reviewer_user_id'],
            'reading_periods' => ['children_decided', 'children_cancelled', 'stamp_opened_by', 'stamp_locked_at', 'write_once_stamps'],
        ];
        foreach ($triggers as $table => $rules) {
            foreach ($rules as $rule) {
                DB::statement(sprintf('drop trigger if exists %s on %s', "trg_{$table}_{$rule}", $table));
            }
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_stamp_actor_when_status(p_table TEXT, p_column TEXT, p_statuses TEXT[])
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              unknown TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table
                               AND column_name = p_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_column;
              END IF;
              IF p_column IN ('created_by', 'updated_by', 'deleted_by') THEN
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
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF status, %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_stamp_actor_when_status(%L, %L)',
                'trg_' || p_table || '_stamp_' || p_column, p_column, p_table, p_column, p_statuses::TEXT
              );
            END; $$;

            DROP FUNCTION IF EXISTS meter_reading_guard_values();
            DROP FUNCTION IF EXISTS meter_consumption(NUMERIC, NUMERIC, NUMERIC, NUMERIC);
            ALTER TABLE reading_periods DROP CONSTRAINT IF EXISTS ck_reading_periods_locked_at;
            ALTER TABLE reading_approvals DROP CONSTRAINT IF EXISTS ck_reading_approvals_reason;
            ALTER TABLE meter_reading_revisions DROP CONSTRAINT IF EXISTS ck_meter_reading_revisions_reason;
            DROP INDEX IF EXISTS uq_meter_reading_period_occupancy;
            DROP INDEX IF EXISTS uq_meter_reading_period_unassigned_meter;
            CREATE UNIQUE INDEX uq_meter_reading_period_occupancy
              ON meter_readings(reading_period_id, meter_occupancy_assignment_id)
              WHERE meter_occupancy_assignment_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_meter_reading_period_unassigned_meter
              ON meter_readings(reading_period_id, meter_id)
              WHERE meter_occupancy_assignment_id IS NULL;
            SQL);
    }
};
