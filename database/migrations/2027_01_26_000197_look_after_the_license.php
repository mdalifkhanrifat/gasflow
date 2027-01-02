<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The license of the installation (Phase 11G, design V7.89): who looks after
 * it, and how much of its limits is used. The counts go over every
 * organization, which the request cannot read, so a narrow lookup gives them:
 * numbers only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES ('platform.license.manage', 'See the license of the installation and install a new one');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'platform.super_admin' AND p.code = 'platform.license.manage';

            CREATE OR REPLACE FUNCTION installation_usage()
            RETURNS TABLE(organizations BIGINT, buildings BIGINT, flats BIGINT, users BIGINT)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
              SELECT (SELECT count(*) FROM organizations WHERE NOT is_deleted),
                     (SELECT count(*) FROM buildings WHERE NOT is_deleted),
                     (SELECT count(*) FROM flats WHERE NOT is_deleted),
                     (SELECT count(*) FROM users WHERE NOT is_deleted)
            $$;
            REVOKE EXECUTE ON FUNCTION installation_usage() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION installation_usage() TO gasflow_app;
            SELECT adopt_integrity_lookup('installation_usage()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION installation_usage();
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = 'platform.license.manage');
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = 'platform.license.manage';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
