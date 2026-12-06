<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who reads and writes what a building pays GasFlow (owner decision D73-3/4,
 * design V7.37): building subscriptions, SaaS invoices and SaaS payments are
 * the platform's own records.
 *
 * - platform.subscription.manage: subscribe a building, issue SaaS invoices
 *   and record their payments (platform super admin).
 * - platform.subscription.view: read them across organizations without a
 *   switch (platform super admin).
 * - subscription.view: the building owner's organization reads its own
 *   (organization admin); a grantee never does.
 *
 * The database rules that need them come with the tables they guard.
 */
return new class extends Migration
{
    private const CODES = ['platform.subscription.manage', 'platform.subscription.view', 'subscription.view'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('platform.subscription.manage', 'Subscribe buildings, issue SaaS invoices and record their payments'),
              ('platform.subscription.view',   'Read the subscriptions, SaaS invoices and payments of every organization'),
              ('subscription.view',            'Read the subscriptions, SaaS invoices and payments of the own buildings');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p
              ON (r.code = 'platform.super_admin' AND p.code IN ('platform.subscription.manage', 'platform.subscription.view'))
              OR (r.code = 'organization.admin' AND p.code = 'subscription.view');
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
