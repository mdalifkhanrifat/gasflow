<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What the current user may do, and a generic rule that writes need a
 * permission (owner decision D62-2, design V7.30).
 *
 * - app_current_user_permissions(building): the permission codes of the
 *   context user, as the union of their roles (no inheritance): their active
 *   platform roles; their organization roles in the context organization
 *   (an active, switched-on membership of an available organization); and,
 *   for a building, their building roles there (an active building membership
 *   in force now, of that membership, while the organization may still access
 *   the building). A lookup owned by gasflow_integrity, so the application's
 *   Gate and the database ask the same question.
 * - app_current_user_has_permission(code, building): one code of that list.
 * - lifecycle_guard_permission(): refuses the write unless the context user
 *   holds the code, for the building of the row when the rule names one
 *   (a column of the row, or the building_id of the parent row the column
 *   points to). Only the maintenance override passes without it. The rule
 *   binds the roles row-level security binds: not the table owner
 *   (migrations) and not a BYPASSRLS role (the integrity role, the test
 *   fixtures' login). An integrity check (it reads the parent row and the
 *   lookup as gasflow_integrity), so the caller is the role set with SET
 *   ROLE, or else the login role.
 * - lifecycle_require_permission(table, code, operations, building column,
 *   parent table) checks its arguments and creates the trigger
 *   trg_<table>_perm_<code> (refused when longer than PostgreSQL's 63
 *   characters, which would cut it and let two rules share a name). Calling
 *   it again replaces the rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_user_permissions(p_building_id BIGINT DEFAULT NULL)
            RETURNS SETOF TEXT LANGUAGE sql STABLE AS $$
              WITH live_user AS (
                SELECT u.id FROM users u
                 WHERE u.id = app_current_user_id() AND u.is_active AND NOT u.is_deleted
              ),
              membership AS (
                SELECT m.id, m.organization_id
                  FROM organization_memberships m
                  JOIN organizations o ON o.id = m.organization_id
                  JOIN live_user lu ON lu.id = m.user_id
                 WHERE m.organization_id = app_current_organization_id()
                   AND m.status = 'active' AND m.is_active AND NOT m.is_deleted
                   AND o.is_active AND NOT o.is_deleted
              ),
              held_roles AS (
                SELECT pur.role_id FROM platform_user_roles pur
                  JOIN live_user lu ON lu.id = pur.user_id
                 WHERE pur.is_active AND NOT pur.is_deleted
                UNION
                SELECT mr.role_id FROM membership_roles mr
                  JOIN membership m ON m.id = mr.membership_id
                 WHERE mr.is_active AND NOT mr.is_deleted
                UNION
                SELECT bmr.role_id FROM building_membership_roles bmr
                  JOIN building_memberships bm ON bm.id = bmr.building_membership_id
                  JOIN membership m ON m.id = bm.organization_membership_id
                 WHERE bm.building_id = p_building_id
                   AND bm.status = 'active' AND bm.is_active AND NOT bm.is_deleted
                   AND bm.valid_from <= now() AND (bm.valid_to IS NULL OR bm.valid_to > now())
                   AND bmr.is_active AND NOT bmr.is_deleted
                   AND organization_can_access_building(m.organization_id, p_building_id)
              )
              SELECT DISTINCT p.code::TEXT
                FROM held_roles h
                JOIN roles r ON r.id = h.role_id AND r.is_active AND NOT r.is_deleted
                JOIN role_permissions rp ON rp.role_id = r.id AND rp.is_active AND NOT rp.is_deleted
                JOIN permissions p ON p.id = rp.permission_id AND p.is_active AND NOT p.is_deleted
            $$;

            CREATE OR REPLACE FUNCTION app_current_user_has_permission(p_code TEXT, p_building_id BIGINT DEFAULT NULL)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT p_code IN (SELECT app_current_user_permissions(p_building_id))
            $$;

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

            CREATE OR REPLACE FUNCTION lifecycle_require_permission(
              p_table TEXT, p_code TEXT, p_operations TEXT[],
              p_building_column TEXT DEFAULT NULL, p_parent_table TEXT DEFAULT NULL
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_perm_' || replace(p_code, '.', '_');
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
              IF p_building_column IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_table
                      AND column_name = p_building_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_building_column;
              END IF;
              IF p_parent_table IS NOT NULL AND (p_building_column IS NULL OR NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_parent_table
                      AND column_name = 'building_id' AND data_type = 'bigint')) THEN
                RAISE EXCEPTION 'Parent table % needs a building_id column and a column of % pointing to it', p_parent_table, p_table;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE %s ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_permission(%L, %L, %L)',
                trigger_name,
                array_to_string(p_operations, ' OR '), p_table,
                p_code, COALESCE(p_building_column, ''), COALESCE(p_parent_table, '')
              );
            END; $$;

            REVOKE EXECUTE ON FUNCTION app_current_user_permissions(BIGINT), app_current_user_has_permission(TEXT, BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app_current_user_permissions(BIGINT), app_current_user_has_permission(TEXT, BIGINT) TO gasflow_app, gasflow_maintenance;
            REVOKE EXECUTE ON FUNCTION lifecycle_require_permission(TEXT, TEXT, TEXT[], TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SELECT adopt_integrity_lookup('app_current_user_permissions(bigint)');
            SELECT adopt_integrity_check('lifecycle_guard_permission()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS lifecycle_require_permission(TEXT, TEXT, TEXT[], TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_permission();
            DROP FUNCTION IF EXISTS app_current_user_has_permission(TEXT, BIGINT);
            DROP FUNCTION IF EXISTS app_current_user_permissions(BIGINT);
            SQL);
    }
};
