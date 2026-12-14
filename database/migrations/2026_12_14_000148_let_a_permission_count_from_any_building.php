<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A permission that counts from any building (owner decision D81-2, design
 * V7.44). A customer belongs to an organization, not to a building, so a
 * building role never counted there and a building manager could not add one.
 *
 * - app_current_user_has_permission_in_any_building(code): held by an
 *   organization or platform role, or by a building role in some building of
 *   the context organization's work.
 * - The generic rule lifecycle_require_permission() takes '*' as the building
 *   column (LifecycleSchema::ANY_BUILDING) for a table without one. Its
 *   signature stays: migrate:fresh keeps functions, so a second signature
 *   would make the calls of earlier migrations ambiguous. The rules declared
 *   before stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_user_has_permission_in_any_building(p_code TEXT)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT p_code IN (SELECT app_current_user_permissions(NULL))
                  OR EXISTS (
                       SELECT 1 FROM building_memberships bm
                         JOIN organization_memberships m ON m.id = bm.organization_membership_id
                        WHERE m.user_id = app_current_user_id()
                          AND m.organization_id = app_current_organization_id()
                          AND p_code IN (SELECT app_current_user_permissions(bm.building_id)))
            $$;
            REVOKE EXECUTE ON FUNCTION app_current_user_has_permission_in_any_building(TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app_current_user_has_permission_in_any_building(TEXT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            CREATE OR REPLACE FUNCTION lifecycle_guard_permission() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              code TEXT := TG_ARGV[0];
              building_column TEXT := NULLIF(TG_ARGV[1], '');
              parent_table TEXT := NULLIF(TG_ARGV[2], '');
              -- The operations the rule names (NULL: a rule declared before V7.36, every event it fires on).
              operations TEXT[] := string_to_array(NULLIF(TG_ARGV[3], ''), ',');
              -- A table without a building: the code counts from a role in any building (V7.44).
              any_building BOOLEAN := COALESCE(building_column = '*', FALSE);
              target JSONB := to_jsonb(CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END);
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              hides BOOLEAN := TG_OP = 'UPDATE'
                AND (to_jsonb(OLD) ->> 'is_deleted') IS DISTINCT FROM (to_jsonb(NEW) ->> 'is_deleted');
              building BIGINT;
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller) THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              -- An update a DELETE-only rule fires on is checked only when it hides or restores the row.
              IF TG_OP = 'UPDATE' AND operations IS NOT NULL AND NOT 'UPDATE' = ANY (operations) AND NOT hides THEN
                RETURN NEW;
              END IF;
              -- A write made by another rule is that rule's (D72), unless it is the caller's delete.
              IF pg_trigger_depth() > 1 AND NOT hides THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF TG_OP = 'UPDATE' AND lifecycle_is_own_transition(TG_TABLE_NAME, to_jsonb(OLD), target) THEN
                RETURN NEW;
              END IF;
              IF building_column IS NOT NULL AND NOT any_building THEN
                building := (target ->> building_column)::BIGINT;
                IF parent_table IS NOT NULL THEN
                  EXECUTE format('SELECT building_id FROM %I WHERE id = $1', parent_table) INTO building USING building;
                END IF;
              END IF;
              IF code NOT IN (SELECT app_current_user_permissions(building))
                 AND NOT (any_building AND app_current_user_has_permission_in_any_building(code)) THEN
                RAISE EXCEPTION '% %: % needs permission % (user %)', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(target ->> 'id', 'row') END,
                  CASE WHEN hides THEN 'delete' ELSE lower(TG_OP) END, code, COALESCE(app_current_user_id()::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_permission()');

            CREATE OR REPLACE FUNCTION lifecycle_require_permission(
              p_table TEXT, p_code TEXT, p_operations TEXT[], p_building_column TEXT DEFAULT NULL, p_parent_table TEXT DEFAULT NULL
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_perm_' || replace(p_code, '.', '_');
              events TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM permissions WHERE code = p_code AND is_active AND NOT is_deleted) THEN
                RAISE EXCEPTION 'Permission % is not in the catalogue', p_code;
              END IF;
              IF cardinality(p_operations) = 0
                 OR EXISTS (SELECT 1 FROM unnest(p_operations) op WHERE op NOT IN ('INSERT', 'UPDATE', 'DELETE')) THEN
                RAISE EXCEPTION 'Operations must be INSERT, UPDATE or DELETE: %', p_operations;
              END IF;
              IF p_building_column IS NOT NULL AND p_building_column <> '*' AND NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_table
                      AND column_name = p_building_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_building_column;
              END IF;
              IF p_parent_table IS NOT NULL AND (p_building_column IS NULL OR p_building_column = '*' OR NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_parent_table
                      AND column_name = 'building_id' AND data_type = 'bigint')) THEN
                RAISE EXCEPTION 'Parent table % needs a building_id column and a column of % pointing to it', p_parent_table, p_table;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;

              -- A soft delete is an UPDATE of is_deleted, so a DELETE rule watches that column too.
              events := array_to_string(p_operations, ' OR ');
              IF 'DELETE' = ANY (p_operations) AND NOT 'UPDATE' = ANY (p_operations) THEN
                events := events || ' OR UPDATE OF is_deleted';
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE %s ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_permission(%L, %L, %L, %L)',
                trigger_name, events, p_table,
                p_code, COALESCE(p_building_column, ''), COALESCE(p_parent_table, ''), array_to_string(p_operations, ',')
              );
            END; $$;
            SQL);
    }

    /**
     * The rule as V7.36 left it (000124), which declared both functions.
     */
    public function down(): void
    {
        (require __DIR__.'/2026_12_04_000124_check_hiding_a_row_as_its_callers_delete.php')->up();

        DB::unprepared('DROP FUNCTION app_current_user_has_permission_in_any_building(TEXT)');
    }
};
