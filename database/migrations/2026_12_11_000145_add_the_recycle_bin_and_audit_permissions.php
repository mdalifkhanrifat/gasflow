<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who opens the recycle bin and the full trail (owner decision D78, design V7.42).
 *
 * - recycle_bin.view: list the hidden rows the caller can see.
 * - recycle_bin.restore: bring one back, with a reason. The database still
 *   checks each table's own rules (row-level security, permission rules).
 * - audit.view: see the device and place of a change in a record's history;
 *   who, when and what changed is shown to anyone who can read the record.
 *
 * Organization admin and platform super admin hold all three.
 */
return new class extends Migration
{
    private const CODES = ['recycle_bin.view', 'recycle_bin.restore', 'audit.view'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('recycle_bin.view',    'List the hidden records the user can see'),
              ('recycle_bin.restore', 'Bring a hidden record back, with a reason'),
              ('audit.view',          'See the device and place of each change in a record''s history');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p
              ON r.code IN ('platform.super_admin', 'organization.admin')
             AND p.code IN ('recycle_bin.view', 'recycle_bin.restore', 'audit.view');
            SQL);
    }

    /**
     * The matrix rows are hard-deleted pivots; the lifecycle guard would keep
     * the permission codes taken, so the owner switches it off for them.
     */
    public function down(): void
    {
        $codes = "'".implode("', '", self::CODES)."'";
        DB::unprepared(<<<SQL
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code IN ({$codes}));
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code IN ({$codes});
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
