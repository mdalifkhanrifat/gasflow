<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Integrity lookups (owner decision D59, design V7.27): read-only functions
 * that answer one question across row-level security, run as
 * gasflow_integrity like the integrity checks (D52).
 *
 * - adopt_integrity_lookup() hands a STABLE, non-trigger function to the
 *   integrity role (SECURITY DEFINER, fixed search_path). STABLE is the
 *   read-only promise: PostgreSQL refuses a write inside it. Later lookups
 *   (such as the webhook gateway lookup, D52-4) call it the same way.
 * - auth_user_id_for_email(): sign-in and password reset know only an email
 *   and have no context yet; this gives the id of the live user with that
 *   email and nothing else, so the user row is then read under its own policy.
 * - app_current_user_is_platform_admin(): whether the context user is an
 *   active platform super admin. The platform_user_roles policy asks it, so it
 *   must not run under that same policy (it would recurse).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION adopt_integrity_lookup(p_function REGPROCEDURE) RETURNS VOID LANGUAGE plpgsql AS $$
            BEGIN
              IF (SELECT prorettype FROM pg_proc WHERE oid = p_function) = 'trigger'::regtype THEN
                RAISE EXCEPTION '% is a trigger function: adopt it with adopt_integrity_check()', p_function;
              END IF;
              IF (SELECT provolatile FROM pg_proc WHERE oid = p_function) = 'v' THEN
                RAISE EXCEPTION '% is VOLATILE: an integrity lookup only reads, declare it STABLE', p_function;
              END IF;
              EXECUTE format('ALTER FUNCTION %s OWNER TO gasflow_integrity', p_function);
              EXECUTE format('ALTER FUNCTION %s SECURITY DEFINER SET search_path = public, pg_temp', p_function);
            END; $$;

            REVOKE EXECUTE ON FUNCTION adopt_integrity_lookup(REGPROCEDURE) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            CREATE OR REPLACE FUNCTION auth_user_id_for_email(p_email TEXT) RETURNS BIGINT LANGUAGE sql STABLE AS $$
              SELECT id FROM users WHERE email = lower(btrim(p_email)) AND NOT is_deleted
            $$;

            CREATE OR REPLACE FUNCTION app_current_user_is_platform_admin() RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (
                SELECT 1
                  FROM platform_user_roles pur
                  JOIN roles r ON r.id = pur.role_id
                  JOIN users u ON u.id = pur.user_id
                 WHERE pur.user_id = app_current_user_id()
                   AND r.code = 'platform.super_admin'
                   AND pur.is_active AND NOT pur.is_deleted
                   AND r.is_active AND NOT r.is_deleted
                   AND u.is_active AND NOT u.is_deleted
              )
            $$;

            REVOKE EXECUTE ON FUNCTION auth_user_id_for_email(TEXT), app_current_user_is_platform_admin() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION auth_user_id_for_email(TEXT), app_current_user_is_platform_admin() TO gasflow_app;

            SELECT adopt_integrity_lookup('auth_user_id_for_email(text)');
            SELECT adopt_integrity_lookup('app_current_user_is_platform_admin()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS app_current_user_is_platform_admin();
            DROP FUNCTION IF EXISTS auth_user_id_for_email(TEXT);
            DROP FUNCTION IF EXISTS adopt_integrity_lookup(REGPROCEDURE);
            SQL);
    }
};
