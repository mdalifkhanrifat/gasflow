<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An access session names only an organization its user works in (owner
 * decision D61-1, design V7.29). The policy lets a user write their own
 * session, so without this they could move it into any organization, whose
 * members would then see its IP, city, device and GPS fix (measured).
 *
 * - user_has_platform_role(): whether the user holds an active platform-scope
 *   role (a helper, SECURITY INVOKER like the others; the staff switch lookup
 *   and this check call it as gasflow_integrity).
 * - validate_access_session_organization(): a new or changed organization
 *   needs an active membership of the session's user, or a platform role (a
 *   staff switch). Earlier rows stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION user_has_platform_role(p_user_id BIGINT) RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (
                SELECT 1
                  FROM platform_user_roles pur
                  JOIN roles r ON r.id = pur.role_id
                  JOIN users u ON u.id = pur.user_id
                 WHERE pur.user_id = p_user_id
                   AND r.scope = 'platform'
                   AND pur.is_active AND NOT pur.is_deleted
                   AND r.is_active AND NOT r.is_deleted
                   AND u.is_active AND NOT u.is_deleted
              )
            $$;

            CREATE OR REPLACE FUNCTION validate_access_session_organization() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.organization_id IS NOT NULL
                 AND (TG_OP = 'INSERT'
                      OR NEW.organization_id IS DISTINCT FROM OLD.organization_id
                      OR NEW.user_id IS DISTINCT FROM OLD.user_id)
                 AND NOT EXISTS (
                       SELECT 1 FROM organization_memberships m
                        WHERE m.user_id = NEW.user_id
                          AND m.organization_id = NEW.organization_id
                          AND m.status = 'active' AND m.is_active AND NOT m.is_deleted)
                 AND NOT user_has_platform_role(NEW.user_id) THEN
                RAISE EXCEPTION 'User % does not work in organization % of this access session', NEW.user_id, NEW.organization_id;
              END IF;
              RETURN NEW;
            END; $$;

            DROP TRIGGER IF EXISTS trg_access_sessions_organization ON access_sessions;
            CREATE TRIGGER trg_access_sessions_organization
              BEFORE INSERT OR UPDATE OF organization_id, user_id ON access_sessions
              FOR EACH ROW EXECUTE FUNCTION validate_access_session_organization();

            SELECT adopt_integrity_check('validate_access_session_organization()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_access_sessions_organization ON access_sessions;
            DROP FUNCTION IF EXISTS validate_access_session_organization();
            DROP FUNCTION IF EXISTS user_has_platform_role(BIGINT);
            SQL);
    }
};
