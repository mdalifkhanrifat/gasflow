<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who works with buildings, flats, customers, occupancies, ownership and
 * setup (owner decision D81, design V7.44). "manage" is add, change and
 * delete; ownership.* covers the owners and the gas vendor of a building,
 * setup.* its pipeline zones and setup tasks. The view codes are asked by the
 * application; the database rules that use the others come with 000150.
 *
 * A first, coarse matrix: finer codes join it the same way, one row each.
 */
return new class extends Migration
{
    private const array CODES = [
        'building.view', 'building.create', 'building.update',
        'flat.view', 'flat.manage', 'customer.view', 'customer.manage',
        'occupancy.view', 'occupancy.manage', 'ownership.view', 'ownership.manage',
        'setup.view', 'setup.manage',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('building.view',    'See the buildings'),
              ('building.create',  'Add a building to the organization'),
              ('building.update',  'Change a building, its status, or delete it'),
              ('flat.view',        'See a building''s flats'),
              ('flat.manage',      'Add, change and delete a building''s flats'),
              ('customer.view',    'See the organization''s customers and their contact details'),
              ('customer.manage',  'Add, change and delete the organization''s customers'),
              ('occupancy.view',   'See who lives in a flat, now and before'),
              ('occupancy.manage', 'Record who moves into and out of a flat'),
              ('ownership.view',   'See a building''s owners and gas vendor, now and before'),
              ('ownership.manage', 'Change a building''s owners and gas vendor'),
              ('setup.view',       'See a building''s pipeline zones and setup tasks'),
              ('setup.manage',     'Add, change and delete a building''s pipeline zones and setup tasks');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id
              FROM (VALUES
                ('platform.super_admin',      ARRAY['building.view', 'flat.view', 'setup.view']),
                ('organization.admin',        ARRAY['building.view', 'building.create', 'building.update',
                                                    'flat.view', 'flat.manage', 'customer.view', 'customer.manage',
                                                    'occupancy.view', 'occupancy.manage', 'ownership.view', 'ownership.manage',
                                                    'setup.view', 'setup.manage']),
                ('organization.vendor_staff', ARRAY['building.view', 'flat.view', 'customer.view', 'occupancy.view']),
                ('building.manager',          ARRAY['building.view', 'flat.view', 'flat.manage', 'customer.view', 'customer.manage',
                                                    'occupancy.view', 'occupancy.manage', 'ownership.view', 'setup.view', 'setup.manage']),
                ('building.caretaker',        ARRAY['building.view', 'flat.view', 'setup.view'])
              ) AS v(role_code, permission_codes)
              JOIN roles r ON r.code = v.role_code
              JOIN permissions p ON p.code = ANY (v.permission_codes);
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
