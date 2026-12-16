<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Occupancy history of a flat (design V7.49). Measured before: an
 * occupancy's type and first day were rewritten, its last day rewritten and
 * cleared again (reopened), a deleted flat or customer got a new occupancy,
 * and a grantee placed the owner's customer by id (a foreign key does not
 * see row-level security).
 *
 * - LifecycleSchema::requireOwnParent(): the parent row belongs to the
 *   organization the writer works in (the customer is the organization's own).
 * - LifecycleSchema::refuseChildrenOfHiddenParent() names its trigger after
 *   the parent from now on, so one table may have the rule for two parents.
 * - An occupancy goes from active to ended or cancelled only; its type and
 *   first day never change, its last day is written once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_own_parent() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              parent_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              organization_column TEXT := TG_ARGV[2];
              parent_id BIGINT := (to_jsonb(NEW) ->> fk_column)::BIGINT;
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              parent_organization BIGINT;
            BEGIN
              -- The schema owner and maintenance write for every organization.
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller)
                 OR lifecycle_override_active() OR parent_id IS NULL THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND (to_jsonb(OLD) ->> fk_column) IS NOT DISTINCT FROM (to_jsonb(NEW) ->> fk_column) THEN
                RETURN NEW;
              END IF;
              EXECUTE format('SELECT %I FROM %I WHERE id = $1', organization_column, parent_table)
                INTO parent_organization USING parent_id;
              -- A missing parent is reported by its foreign key.
              IF parent_organization IS NOT NULL AND parent_organization IS DISTINCT FROM app_current_organization_id() THEN
                RAISE EXCEPTION '% % belongs to organization %: %.% takes one of organization %', parent_table, parent_id,
                  parent_organization, TG_TABLE_NAME, fk_column, COALESCE(app_current_organization_id()::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege', HINT = 'Choose one of your own organization.';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_own_parent()');

            CREATE OR REPLACE FUNCTION lifecycle_require_own_parent(
              p_table TEXT, p_name TEXT, p_parent TEXT, p_column TEXT, p_organization_column TEXT
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_table || '_own_' || p_name;
            BEGIN
              PERFORM lifecycle_assert_status_link(p_table, p_parent, p_column, '{}', '{}', p_name);
              PERFORM lifecycle_assert_status_link(p_parent, p_parent, p_organization_column, '{}', '{}', p_name);
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_own_parent(%L, %L, %L)',
                trigger_name, p_column, p_table, p_parent, p_column, p_organization_column
              );
            END; $$;

            -- Same arguments (never changed); the trigger is named after the parent from V7.49 on.
            CREATE OR REPLACE FUNCTION lifecycle_refuse_children_of_hidden_parent(p_table TEXT, p_parent TEXT, p_column TEXT)
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_table || '_hidden_' || p_parent;
            BEGIN
              PERFORM lifecycle_assert_status_link(p_table, p_parent, p_column, '{}', '{}', 'hidden_parent');
              PERFORM lifecycle_allow_integrity_lock(p_parent);
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF %I, is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_hidden_parent(%L, %L)',
                trigger_name, p_column, p_table, p_parent, p_column
              );
            END; $$;

            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_require_own_parent(TEXT, TEXT, TEXT, TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            REVOKE EXECUTE ON FUNCTION lifecycle_refuse_children_of_hidden_parent(TEXT, TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            INSERT INTO status_definitions(entity_name, code, label, tone, implies_active, is_initial, is_terminal, sort_order, translations) VALUES
              ('flat_occupancies', 'active',    'Active',    'success', TRUE,  TRUE,  FALSE, 10, '{"bn": {"label": "সক্রিয়"}}'),
              ('flat_occupancies', 'ended',     'Ended',     'muted',   FALSE, FALSE, TRUE,  20, '{"bn": {"label": "সমাপ্ত"}}'),
              ('flat_occupancies', 'cancelled', 'Cancelled', 'danger',  FALSE, FALSE, TRUE,  30, '{"bn": {"label": "বাতিল"}}');
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'flat_occupancies';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('flat_occupancies', 'active', 'ended',     'occupancy.manage'),
              ('flat_occupancies', 'active', 'cancelled', 'occupancy.manage');
            SQL);

        LifecycleSchema::freezeColumns('flat_occupancies', ['occupancy_type', 'valid_from'], editableStatuses: [], name: 'placement');
        LifecycleSchema::writeOnce('flat_occupancies', ['valid_to'], name: 'end');
        LifecycleSchema::refuseChildrenOfHiddenParent('flat_occupancies', parent: 'flats', foreignKey: 'flat_id');
        LifecycleSchema::refuseChildrenOfHiddenParent('flat_occupancies', parent: 'customers', foreignKey: 'customer_id');
        LifecycleSchema::requireOwnParent('flat_occupancies', parent: 'customers', foreignKey: 'customer_id',
            organizationColumn: 'tenant_organization_id', name: 'customer');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_flat_occupancies_freeze_placement ON flat_occupancies;
            DROP TRIGGER IF EXISTS trg_flat_occupancies_write_once_end ON flat_occupancies;
            DROP TRIGGER IF EXISTS trg_flat_occupancies_hidden_flats ON flat_occupancies;
            DROP TRIGGER IF EXISTS trg_flat_occupancies_hidden_customers ON flat_occupancies;
            DROP TRIGGER IF EXISTS trg_flat_occupancies_own_customer ON flat_occupancies;
            DELETE FROM status_transitions WHERE entity_name = 'flat_occupancies';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'flat_occupancies';
            DELETE FROM status_definitions WHERE entity_name = 'flat_occupancies';
            DROP FUNCTION IF EXISTS lifecycle_require_own_parent(TEXT, TEXT, TEXT, TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_own_parent();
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
            SQL);
    }
};
