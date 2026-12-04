<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Writes made by a database rule (owner decision D72, design V7.35). The
 * permission rule asks the login role, so a row that another rule's trigger
 * writes (such as the placements a revoked grant ends) would need the
 * permission of whoever set that rule off, or of a job without a user.
 *
 * lifecycle_guard_permission() now passes a write made inside another
 * trigger (pg_trigger_depth() > 1): the statement that set it off was
 * checked by its own rules, and the database rule decides what it writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replace(<<<'SQL'
              IF pg_trigger_depth() > 1 THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
            SQL);
    }

    public function down(): void
    {
        $this->replace('');
    }

    /**
     * @param  literal-string  $nested  the early return for a write made inside another trigger, or nothing
     */
    private function replace(string $nested): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION lifecycle_guard_permission() RETURNS TRIGGER LANGUAGE plpgsql AS \$\$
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
            {$nested}
              IF lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              IF TG_OP = 'UPDATE' AND lifecycle_is_own_transition(TG_TABLE_NAME, to_jsonb(OLD), target) THEN
                RETURN NEW;
              END IF;
              IF building_column IS NOT NULL THEN
                building := (target ->> building_column)::BIGINT;
                IF parent_table IS NOT NULL THEN
                  EXECUTE format('SELECT building_id FROM %I WHERE id = \$1', parent_table) INTO building USING building;
                END IF;
              END IF;
              IF code NOT IN (SELECT app_current_user_permissions(building)) THEN
                RAISE EXCEPTION '% %: % needs permission % (user %)', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(target ->> 'id', 'row') END,
                  lower(TG_OP), code, COALESCE(app_current_user_id()::TEXT, 'none')
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; \$\$;
            SELECT adopt_integrity_check('lifecycle_guard_permission()');
            SQL);
    }
};
