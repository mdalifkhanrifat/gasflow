<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A user account is changed only by its own user (owner decision D65-3,
 * design V7.32). Measured before: the users policy let every member of the
 * context organization update every other member's row, so a staff member
 * changed an admin's password and email, and any member created users with a
 * password of their choosing.
 *
 * - lifecycle_guard_own_row(): refuses the write unless the row's user
 *   column names the context user (app.user_id), before and after the
 *   change. Only the maintenance override passes. Like row-level security it
 *   binds neither the table owner (migrations) nor BYPASSRLS roles.
 * - lifecycle_own_row_only(table, column, operations) checks its arguments
 *   and creates the trigger trg_<table>_own_row. Calling it again replaces
 *   the rule.
 * - users: updated only by themselves (every application write already runs
 *   as the user: sign-in, password reset, two-factor, language); a new user
 *   needs membership.invite (an invitation).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_own_row() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              col TEXT := TG_ARGV[0];
              actor BIGINT := app_current_user_id();
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              before_owner BIGINT := (to_jsonb(OLD) ->> col)::BIGINT;
              after_owner BIGINT := CASE WHEN TG_OP = 'UPDATE' THEN (to_jsonb(NEW) ->> col)::BIGINT ELSE before_owner END;
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller) THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF actor IS NULL OR before_owner IS DISTINCT FROM actor OR after_owner IS DISTINCT FROM actor THEN
                RAISE EXCEPTION '% %: % only by its own user (user %)', TG_TABLE_NAME,
                  COALESCE(to_jsonb(OLD) ->> 'id', 'row'), lower(TG_OP), COALESCE(actor::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_own_row_only(p_table TEXT, p_column TEXT, p_operations TEXT[])
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_own_row';
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_schema = current_schema() AND table_name = p_table
                               AND column_name = p_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_column;
              END IF;
              IF cardinality(p_operations) = 0
                 OR EXISTS (SELECT 1 FROM unnest(p_operations) op WHERE op NOT IN ('UPDATE', 'DELETE')) THEN
                RAISE EXCEPTION 'Operations must be UPDATE or DELETE: %', p_operations;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE %s ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_own_row(%L)',
                trigger_name, array_to_string(p_operations, ' OR '), p_table, p_column
              );
            END; $$;

            REVOKE EXECUTE ON FUNCTION lifecycle_own_row_only(TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);

        LifecycleSchema::ownRowOnly('users', 'id', ['UPDATE', 'DELETE']);
        LifecycleSchema::requirePermission('users', 'membership.invite', ['INSERT']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_users_perm_membership_invite ON users;
            DROP TRIGGER IF EXISTS trg_users_own_row ON users;
            DROP FUNCTION IF EXISTS lifecycle_own_row_only(TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_own_row();
            SQL);
    }
};
