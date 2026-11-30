<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A step that only the row's own user takes (owner decision D65-1, design
 * V7.32): accepting an invitation. Measured before: the invitee could not
 * accept (the permission rule wanted membership.update), while an admin
 * moved someone's invitation to active without them, through suspended or
 * by inserting it active.
 *
 * - status_transitions.own_user_column / own_columns: the transition is the
 *   own step of the user that column names, and changes only the status and
 *   the listed columns.
 * - lifecycle_guard_own_transition(): the step is taken only by that user
 *   (app.user_id, the same before and after) and changes nothing else, and
 *   nobody inserts a row already in its target status. Binds whom row-level
 *   security binds; only the maintenance override passes.
 * - lifecycle_is_own_transition(): whether a change is such a step of the
 *   context user; the permission rule lets it through (the step needs no
 *   permission, it is the user's own consent).
 * - lifecycle_own_transition(table, user column, from, to, columns) records
 *   the step and creates trg_<table>_own_transition. Calling it again
 *   replaces the step.
 * - organization_memberships: enforced transitions, and invited -> active is
 *   the invitee's own step (with joined_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE status_transitions
              ADD COLUMN own_user_column VARCHAR(63),
              ADD COLUMN own_columns TEXT[],
              ADD CONSTRAINT ck_status_transitions_own_columns CHECK (own_columns IS NULL OR own_user_column IS NOT NULL);

            CREATE OR REPLACE FUNCTION lifecycle_is_own_transition(p_table TEXT, p_old JSONB, p_new JSONB)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (
                SELECT 1 FROM status_transitions t
                 WHERE t.entity_name = lifecycle_status_set(p_table)
                   AND t.from_code = p_old ->> 'status' AND t.to_code = p_new ->> 'status'
                   AND t.is_active AND t.own_user_column IS NOT NULL
                   AND (p_old ->> t.own_user_column)::BIGINT = app_current_user_id()
                   AND (p_new ->> t.own_user_column)::BIGINT = app_current_user_id()
              )
            $$;

            CREATE OR REPLACE FUNCTION lifecycle_guard_own_transition() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              actor BIGINT := app_current_user_id();
              step status_transitions%ROWTYPE;
              changed TEXT[];
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller)
                 OR lifecycle_override_active() THEN
                RETURN NEW;
              END IF;

              IF TG_OP = 'INSERT' THEN
                SELECT * INTO step FROM status_transitions
                 WHERE entity_name = lifecycle_status_set(TG_TABLE_NAME) AND to_code = NEW.status
                   AND is_active AND own_user_column IS NOT NULL
                 LIMIT 1;
                IF FOUND THEN
                  RAISE EXCEPTION '% new row: starts as %, only its user moves it to %', TG_TABLE_NAME, step.from_code, NEW.status
                    USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
              END IF;

              SELECT * INTO step FROM status_transitions
               WHERE entity_name = lifecycle_status_set(TG_TABLE_NAME)
                 AND from_code = OLD.status AND to_code = NEW.status
                 AND is_active AND own_user_column IS NOT NULL;
              IF NOT FOUND THEN
                RETURN NEW;
              END IF;
              IF actor IS NULL
                 OR (to_jsonb(OLD) ->> step.own_user_column)::BIGINT IS DISTINCT FROM actor
                 OR (to_jsonb(NEW) ->> step.own_user_column)::BIGINT IS DISTINCT FROM actor THEN
                RAISE EXCEPTION '% %: % -> % only by its own user (user %)', TG_TABLE_NAME, OLD.id, OLD.status, NEW.status,
                  COALESCE(actor::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              SELECT array_agg(n.key ORDER BY n.key) INTO changed
                FROM jsonb_each(to_jsonb(NEW)) n
               WHERE n.value IS DISTINCT FROM to_jsonb(OLD) -> n.key
                 AND n.key <> ALL (ARRAY['status', 'is_active', 'updated_at', 'updated_by', 'updated_session_id']
                                   || COALESCE(step.own_columns, '{}'));
              IF changed IS NOT NULL THEN
                RAISE EXCEPTION '% %: % -> % changes only the status and %, not %', TG_TABLE_NAME, OLD.id, OLD.status, NEW.status,
                  COALESCE(array_to_string(step.own_columns, ', '), 'nothing else'), array_to_string(changed, ', ')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN NEW;
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_own_transition(
              p_table TEXT, p_user_column TEXT, p_from TEXT, p_to TEXT, p_columns TEXT[] DEFAULT '{}'
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              status_set TEXT;
              trigger_name TEXT := 'trg_' || p_table || '_own_transition';
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table
                               AND column_name = p_user_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_user_column;
              END IF;
              IF EXISTS (SELECT 1 FROM unnest(p_columns) c
                          WHERE c NOT IN (SELECT column_name FROM information_schema.columns
                                           WHERE table_schema = current_schema() AND table_name = p_table)) THEN
                RAISE EXCEPTION 'Table % lacks a column of %', p_table, p_columns;
              END IF;
              IF p_user_column = ANY (p_columns) THEN
                RAISE EXCEPTION 'The own step cannot change its user column %', p_user_column;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              status_set := lifecycle_status_set(p_table);
              IF NOT EXISTS (SELECT 1 FROM status_transitions
                              WHERE entity_name = status_set AND from_code = p_from AND to_code = p_to) THEN
                RAISE EXCEPTION 'Status transition % -> % is not defined for %', p_from, p_to, status_set;
              END IF;

              UPDATE status_transitions
                 SET own_user_column = p_user_column, own_columns = NULLIF(p_columns, '{}')
               WHERE entity_name = status_set AND from_code = p_from AND to_code = p_to;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_own_transition()',
                trigger_name, p_table
              );
            END; $$;

            SELECT adopt_integrity_check('lifecycle_guard_own_transition()');
            REVOKE EXECUTE ON FUNCTION lifecycle_own_transition(TEXT, TEXT, TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            CREATE OR REPLACE FUNCTION lifecycle_guard_permission() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              code TEXT := TG_ARGV[0];
              building_column TEXT := NULLIF(TG_ARGV[1], '');
              parent_table TEXT := NULLIF(TG_ARGV[2], '');
              target JSONB := to_jsonb(CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END);
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              building BIGINT;
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller) THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF TG_OP = 'UPDATE' AND lifecycle_is_own_transition(TG_TABLE_NAME, to_jsonb(OLD), target) THEN
                RETURN NEW;
              END IF;
              IF building_column IS NOT NULL THEN
                building := (target ->> building_column)::BIGINT;
                IF parent_table IS NOT NULL THEN
                  EXECUTE format('SELECT building_id FROM %I WHERE id = $1', parent_table) INTO building USING building;
                END IF;
              END IF;
              IF code NOT IN (SELECT app_current_user_permissions(building)) THEN
                RAISE EXCEPTION '% %: % needs permission % (user %)', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(target ->> 'id', 'row') END,
                  lower(TG_OP), code, COALESCE(app_current_user_id()::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_permission()');

            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'organization_memberships';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('organization_memberships', 'invited',   'active',    NULL),
              ('organization_memberships', 'invited',   'revoked',   'membership.update'),
              ('organization_memberships', 'active',    'suspended', 'membership.update'),
              ('organization_memberships', 'active',    'revoked',   'membership.update'),
              ('organization_memberships', 'suspended', 'active',    'membership.update'),
              ('organization_memberships', 'suspended', 'revoked',   'membership.update');
            SQL);

        LifecycleSchema::ownTransition('organization_memberships', 'user_id', from: 'invited', to: 'active', columns: ['joined_at']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_organization_memberships_own_transition ON organization_memberships;
            DELETE FROM status_transitions WHERE entity_name = 'organization_memberships';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'organization_memberships';

            CREATE OR REPLACE FUNCTION lifecycle_guard_permission() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              code TEXT := TG_ARGV[0];
              building_column TEXT := NULLIF(TG_ARGV[1], '');
              parent_table TEXT := NULLIF(TG_ARGV[2], '');
              target JSONB := to_jsonb(CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END);
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              building BIGINT;
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller) THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF building_column IS NOT NULL THEN
                building := (target ->> building_column)::BIGINT;
                IF parent_table IS NOT NULL THEN
                  EXECUTE format('SELECT building_id FROM %I WHERE id = $1', parent_table) INTO building USING building;
                END IF;
              END IF;
              IF code NOT IN (SELECT app_current_user_permissions(building)) THEN
                RAISE EXCEPTION '% %: % needs permission % (user %)', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(target ->> 'id', 'row') END,
                  lower(TG_OP), code, COALESCE(app_current_user_id()::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_permission()');

            DROP FUNCTION IF EXISTS lifecycle_own_transition(TEXT, TEXT, TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_own_transition();
            DROP FUNCTION IF EXISTS lifecycle_is_own_transition(TEXT, JSONB, JSONB);
            ALTER TABLE status_transitions DROP CONSTRAINT IF EXISTS ck_status_transitions_own_columns,
              DROP COLUMN IF EXISTS own_columns, DROP COLUMN IF EXISTS own_user_column;
            SQL);
    }
};
