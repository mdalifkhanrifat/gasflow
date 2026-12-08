<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The platform finds every organization (owner decision D73-4, design
 * V7.39): row-level security shows the super admin only the organizations it
 * created, so it could not find one to switch into.
 *
 * - platform.organization_directory: list every organization with its
 *   member and building counts, and the buildings of one with their running
 *   subscription, without a switch (platform super admin).
 *
 * The narrow lookups that need it come next; tenant rows stay closed.
 */
return new class extends Migration
{
    private const CODE = 'platform.organization_directory';

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('platform.organization_directory', 'List every organization and its buildings with their subscription');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p
              ON r.code = 'platform.super_admin' AND p.code = 'platform.organization_directory';
            SQL);
    }

    /**
     * The matrix row is a hard-deleted pivot; the lifecycle guard would keep
     * the permission code taken, so the owner switches it off for it.
     */
    public function down(): void
    {
        $code = self::CODE;
        DB::unprepared(<<<SQL
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = '{$code}');
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = '{$code}';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
