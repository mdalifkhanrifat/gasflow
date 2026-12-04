<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * platform.catalogue.manage (owner decision D73-1, design V7.36): maintain
 * what GasFlow sells and the shared lists every organization picks from:
 * SaaS plans, their versions, features and default feature sets, meter types
 * and payment methods, and the display text of features and integration
 * providers. Held by the platform super admin; the database rules that need
 * it come with the catalogues they guard.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('platform.catalogue.manage', 'Maintain the SaaS plans and the shared catalogues');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
             WHERE r.code = 'platform.super_admin' AND p.code = 'platform.catalogue.manage';
            SQL);
    }

    /**
     * The matrix row is a hard-deleted pivot; the lifecycle guard would keep
     * the permission code taken, so the owner switches it off for it.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = 'platform.catalogue.manage');
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = 'platform.catalogue.manage';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
