<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Platform staff switch into one organization (owner decisions D58 Q4 and
 * D61-2, design V7.29). Without a context they cannot see the organization
 * they name, so two integrity lookups answer for the server:
 *
 * - app_current_user_has_platform_role(): whether the context user holds an
 *   active platform-scope role.
 * - platform_switch_organization_id(public_id): the organization's id when the
 *   context user holds such a role and the organization is not deleted (any
 *   status: staff set up a pending one or look into a suspended one),
 *   otherwise NULL. Only the id; the row is then read inside its context.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_user_has_platform_role() RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT user_has_platform_role(app_current_user_id())
            $$;

            CREATE OR REPLACE FUNCTION platform_switch_organization_id(p_public_id TEXT) RETURNS BIGINT LANGUAGE sql STABLE AS $$
              SELECT o.id FROM organizations o
               WHERE o.public_id = p_public_id AND NOT o.is_deleted
                 AND app_current_user_has_platform_role()
            $$;

            REVOKE EXECUTE ON FUNCTION app_current_user_has_platform_role(), platform_switch_organization_id(TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app_current_user_has_platform_role(), platform_switch_organization_id(TEXT) TO gasflow_app;

            SELECT adopt_integrity_lookup('app_current_user_has_platform_role()');
            SELECT adopt_integrity_lookup('platform_switch_organization_id(text)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform_switch_organization_id(TEXT);
            DROP FUNCTION IF EXISTS app_current_user_has_platform_role();
            SQL);
    }
};
