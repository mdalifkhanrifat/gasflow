<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The permissions of Phase 4 and the roles that hold them (owner decisions
 * D58 Q7 and D62-3, design V7.30). Deny by default, no inheritance: a user
 * holds the union of their roles, and a building role counts only in its
 * building. Platform staff switched into an organization only read (D62-4),
 * so the super admin holds no organization write. The transition permissions
 * get their roles with their own pages in later phases.
 */
return new class extends Migration
{
    private const array CODES = [
        'organization.view', 'organization.create', 'organization.update',
        'membership.view', 'membership.invite', 'membership.update', 'membership.assign_role',
        'role.view',
        'building_access.view', 'building_access.grant', 'building_access.revoke',
        'building_membership.view', 'building_membership.assign',
        'platform_role.assign', 'platform.organization_switch',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('organization.view',            'See the organization''s profile'),
              ('organization.create',          'Create an organization'),
              ('organization.update',          'Edit the organization''s profile'),
              ('membership.view',              'See the organization''s members and their users'),
              ('membership.invite',            'Invite a user into the organization'),
              ('membership.update',            'Suspend, restore or revoke a membership'),
              ('membership.assign_role',       'Give or take a member''s organization roles'),
              ('role.view',                    'See the roles and the permissions they hold'),
              ('building_access.view',         'See the building access grants'),
              ('building_access.grant',        'Grant another organization access to a building'),
              ('building_access.revoke',       'End a building access grant'),
              ('building_membership.view',     'See who works in a building and their building roles'),
              ('building_membership.assign',   'Assign a member to a building and give or take building roles'),
              ('platform_role.assign',         'Give or take platform roles'),
              ('platform.organization_switch', 'Switch into an organization as platform staff, to read');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id
              FROM (VALUES
                ('platform.super_admin',      'organization.view'),
                ('platform.super_admin',      'organization.create'),
                ('platform.super_admin',      'role.view'),
                ('platform.super_admin',      'platform_role.assign'),
                ('platform.super_admin',      'platform.organization_switch'),
                ('organization.admin',        'organization.view'),
                ('organization.admin',        'organization.update'),
                ('organization.admin',        'membership.view'),
                ('organization.admin',        'membership.invite'),
                ('organization.admin',        'membership.update'),
                ('organization.admin',        'membership.assign_role'),
                ('organization.admin',        'role.view'),
                ('organization.admin',        'building_access.view'),
                ('organization.admin',        'building_access.grant'),
                ('organization.admin',        'building_access.revoke'),
                ('organization.admin',        'building_membership.view'),
                ('organization.admin',        'building_membership.assign'),
                ('organization.vendor_staff', 'organization.view'),
                ('organization.vendor_staff', 'membership.view'),
                ('organization.vendor_staff', 'role.view'),
                ('organization.vendor_staff', 'building_access.view'),
                ('organization.vendor_staff', 'building_membership.view'),
                ('building.manager',          'organization.view'),
                ('building.manager',          'building_membership.view'),
                ('building.manager',          'building_membership.assign'),
                ('building.caretaker',        'organization.view')
              ) AS v(role_code, permission_code)
              JOIN roles r ON r.code = v.role_code
              JOIN permissions p ON p.code = v.permission_code;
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
