<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Setup task progress and pipeline zones (design V7.50, Phase 6F-1). Measured
 * before: a task's status moved anywhere (completed back to pending), its
 * completion time and person were rewritten, the person named anyone, and a
 * zone with open tasks was hidden or got new tasks while hidden.
 *
 * - LifecycleSchema::stampActorWhenStatus(): a "done by" column gets the
 *   context user when a row reaches one of the statuses; a value naming
 *   anyone else is refused. Without a user context (schema owner, seeding)
 *   a given value is kept; a runtime write always has one (requirePermission).
 * - A task goes pending → in progress / blocked / completed / cancelled, in
 *   progress → blocked / completed / cancelled, blocked → in progress /
 *   cancelled (setup.manage); completed and cancelled are final.
 * - Completing stamps completed_at and completed_by; both are written once.
 * - A zone with an open task is not hidden; a hidden zone gets no task.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_stamp_actor_when_status() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              col TEXT := TG_ARGV[0];
              statuses TEXT[] := TG_ARGV[1]::TEXT[];
              actor BIGINT := app_current_user_id();
              given BIGINT := (to_jsonb(NEW) ->> col)::BIGINT;
            BEGIN
              IF lifecycle_override_active() OR NOT (NEW.status = ANY (statuses)) THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND NEW.status IS NOT DISTINCT FROM OLD.status THEN
                RETURN NEW;
              END IF;
              IF given IS NULL THEN
                IF actor IS NOT NULL THEN
                  NEW := jsonb_populate_record(NEW, jsonb_build_object(col, actor));
                END IF;
              ELSIF actor IS NOT NULL AND given IS DISTINCT FROM actor THEN
                RAISE EXCEPTION '% %: % must be the current user (%), not user %', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(to_jsonb(NEW) ->> 'id', '?') END, col, actor, given
                  USING HINT = 'Leave it empty: it is filled from app.user_id.';
              END IF;
              RETURN NEW;
            END; $$;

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

            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_stamp_actor_when_status(TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'building_setup_tasks';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('building_setup_tasks', 'pending',     'in_progress', 'setup.manage'),
              ('building_setup_tasks', 'pending',     'blocked',     'setup.manage'),
              ('building_setup_tasks', 'pending',     'completed',   'setup.manage'),
              ('building_setup_tasks', 'pending',     'cancelled',   'setup.manage'),
              ('building_setup_tasks', 'in_progress', 'blocked',     'setup.manage'),
              ('building_setup_tasks', 'in_progress', 'completed',   'setup.manage'),
              ('building_setup_tasks', 'in_progress', 'cancelled',   'setup.manage'),
              ('building_setup_tasks', 'blocked',     'in_progress', 'setup.manage'),
              ('building_setup_tasks', 'blocked',     'cancelled',   'setup.manage');
            SQL);

        LifecycleSchema::stampWhenStatus('building_setup_tasks', 'completed_at', ['completed']);
        LifecycleSchema::stampActorWhenStatus('building_setup_tasks', 'completed_by', ['completed']);
        LifecycleSchema::writeOnce('building_setup_tasks', ['completed_at', 'completed_by'], name: 'completion');
        LifecycleSchema::refuseHidingWithChildren('pipeline_zones', child: 'building_setup_tasks', foreignKey: 'pipeline_zone_id',
            childStatuses: ['pending', 'in_progress', 'blocked']);
        LifecycleSchema::refuseChildrenOfHiddenParent('building_setup_tasks', parent: 'pipeline_zones', foreignKey: 'pipeline_zone_id');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_setup_tasks_stamp_completed_at ON building_setup_tasks;
            DROP TRIGGER IF EXISTS trg_building_setup_tasks_stamp_completed_by ON building_setup_tasks;
            DROP TRIGGER IF EXISTS trg_building_setup_tasks_write_once_completion ON building_setup_tasks;
            DROP TRIGGER IF EXISTS trg_building_setup_tasks_hidden_pipeline_zones ON building_setup_tasks;
            DROP TRIGGER IF EXISTS trg_pipeline_zones_hide_building_setup_tasks ON pipeline_zones;
            DELETE FROM status_transitions WHERE entity_name = 'building_setup_tasks';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'building_setup_tasks';
            DROP FUNCTION IF EXISTS lifecycle_stamp_actor_when_status(TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_stamp_actor_when_status();
            SQL);
    }
};
