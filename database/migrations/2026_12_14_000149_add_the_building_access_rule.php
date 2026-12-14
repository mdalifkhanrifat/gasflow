<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Whose people write a building's records (owner decision D81-3, design
 * V7.44). An organization role counts in every building its organization can
 * reach, so the permission rule alone let a grantee's admin write the owner's
 * flats under a read-only grant.
 *
 * - organization_holds_building_access(organization, building, access roles):
 *   it owns the building, or holds a grant in force today with one of the
 *   roles.
 * - Generic rule lifecycle_require_building_access(table, operations, access
 *   roles, building column[, parent table])
 *   (LifecycleSchema::requireBuildingAccess()): a write of the named
 *   operations is refused unless the context organization holds that access.
 *   No role named: only the owner. It binds whom the permission rule binds
 *   and checks hiding a row as the caller's delete, as that rule does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION organization_holds_building_access(p_organization_id BIGINT, p_building_id BIGINT, p_access_roles TEXT[])
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (
                       SELECT 1 FROM buildings b
                        WHERE b.id = p_building_id AND b.tenant_organization_id = p_organization_id)
                  OR EXISTS (
                       SELECT 1 FROM building_access_grants g
                        WHERE g.building_id = p_building_id
                          AND g.grantee_organization_id = p_organization_id
                          AND g.access_role = ANY (p_access_roles)
                          AND g.status = 'active'
                          AND g.valid_from <= CURRENT_DATE
                          AND (g.valid_to IS NULL OR g.valid_to >= CURRENT_DATE))
            $$;
            REVOKE EXECUTE ON FUNCTION organization_holds_building_access(BIGINT, BIGINT, TEXT[]) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION organization_holds_building_access(BIGINT, BIGINT, TEXT[]) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            CREATE OR REPLACE FUNCTION lifecycle_guard_building_access() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              access_roles TEXT[] := COALESCE(string_to_array(NULLIF(TG_ARGV[0], ''), ','), '{}');
              building_column TEXT := TG_ARGV[1];
              parent_table TEXT := NULLIF(TG_ARGV[2], '');
              target JSONB := to_jsonb(CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END);
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              hides BOOLEAN := TG_OP = 'UPDATE'
                AND (to_jsonb(OLD) ->> 'is_deleted') IS DISTINCT FROM (to_jsonb(NEW) ->> 'is_deleted');
              building BIGINT;
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller)
                 -- A write made by another rule is that rule's (D72), unless it is the caller's delete.
                 OR (pg_trigger_depth() > 1 AND NOT hides)
                 OR lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              building := (target ->> building_column)::BIGINT;
              IF parent_table IS NOT NULL THEN
                EXECUTE format('SELECT building_id FROM %I WHERE id = $1', parent_table) INTO building USING building;
              END IF;
              IF building IS NOT NULL
                 AND NOT organization_holds_building_access(app_current_organization_id(), building, access_roles) THEN
                RAISE EXCEPTION '% %: building % is written by its owner%, not by organization %', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(target ->> 'id', 'row') END, building,
                  CASE WHEN cardinality(access_roles) = 0 THEN '' ELSE ' or under a grant as ' || array_to_string(access_roles, ', ') END,
                  COALESCE(app_current_organization_id()::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_building_access()');

            CREATE OR REPLACE FUNCTION lifecycle_require_building_access(p_table TEXT, p_operations TEXT[], p_access_roles TEXT[],
                                                                         p_building_column TEXT, p_parent_table TEXT DEFAULT NULL)
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_building_access';
              problem TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF COALESCE(cardinality(p_operations), 0) = 0
                 OR EXISTS (SELECT 1 FROM unnest(p_operations) op WHERE op NOT IN ('INSERT', 'UPDATE', 'DELETE')) THEN
                RAISE EXCEPTION 'Operations must be INSERT, UPDATE or DELETE: %', p_operations;
              END IF;
              -- The access roles a grant may have are the values of its CHECK.
              SELECT string_agg(r, ', ') INTO problem FROM unnest(p_access_roles) r
               WHERE NOT EXISTS (SELECT 1 FROM pg_constraint c
                                  WHERE c.conrelid = 'building_access_grants'::regclass AND c.contype = 'c'
                                    AND pg_get_constraintdef(c.oid) LIKE '%access_role%'
                                    AND position(quote_literal(r) IN pg_get_constraintdef(c.oid)) > 0);
              IF problem IS NOT NULL THEN
                RAISE EXCEPTION 'Unknown access role of a building grant: %', problem;
              END IF;
              IF NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_table
                      AND column_name = p_building_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_building_column;
              END IF;
              IF p_parent_table IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_parent_table
                      AND column_name = 'building_id' AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Parent table % needs a building_id column', p_parent_table;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE %s ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_building_access(%L, %L, %L)',
                trigger_name, array_to_string(p_operations, ' OR '), p_table,
                array_to_string(p_access_roles, ','), p_building_column, COALESCE(p_parent_table, '')
              );
            END; $$;
            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_require_building_access(TEXT, TEXT[], TEXT[], TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS lifecycle_require_building_access(TEXT, TEXT[], TEXT[], TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_building_access();
            DROP FUNCTION IF EXISTS organization_holds_building_access(BIGINT, BIGINT, TEXT[]);
            SQL);
    }
};
