<?php

/**
 * Migration group 16: the permission catalogue and the actor roles every
 * environment has (owner decision D53, design V7.26; design SQL tests 193
 * to 195), and the Phase 4 permissions with their role matrix (D58 Q7, D62-3,
 * design V7.30).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Codes added with their pages (Phase 4 and on), not named by a status transition. */
const PAGE_PERMISSIONS = [
    'organization.view', 'organization.create', 'organization.update',
    'membership.view', 'membership.invite', 'membership.update', 'membership.assign_role',
    'role.view',
    'building_access.view', 'building_access.grant', 'building_access.revoke',
    'building_membership.view', 'building_membership.assign',
    'platform_role.assign', 'platform.organization_switch', 'platform.two_factor_reset',
    'platform.catalogue.manage', 'platform.license.manage',
    'platform.subscription.manage', 'platform.subscription.view', 'subscription.view',
    'platform.organization_directory',
    'recycle_bin.view', 'recycle_bin.restore', 'audit.view',
    'building.view', 'building.create', 'building.update', 'flat.view', 'flat.manage', 'customer.view', 'customer.manage',
    'occupancy.view', 'occupancy.manage', 'ownership.view', 'ownership.manage', 'setup.view', 'setup.manage',
    'meter.view', 'meter.manage', 'reading.view', 'reading.submit', 'reading_period.manage', 'reconciliation.view',
    'gas_supply.view', 'gas_supply.record', 'tariff.view', 'tariff.manage', 'billing.view', 'billing.manage', 'payment.record', 'ledger.close', 'payment_gateway.manage',
];

/** Transition codes (V7.26) that Phase 7 gives to roles (D83); the others wait for their phase. */
const METERING_TRANSITION_PERMISSIONS = [
    'meter_reading.approve', 'meter_reading.revise', 'reading_period.approve', 'reading_period.lock', 'reading_period.cancel', 'reconciliation.review',
];

/** Those of gas supply receipts, given in V7.58. */
const GAS_SUPPLY_TRANSITION_PERMISSIONS = ['gas_supply.verify', 'gas_supply.cancel', 'supply_change.verify'];

/** Those of billing given so far (V7.61, V7.62, V7.64, V7.68); the rest come with their part of Phase 8. */
const BILLING_TRANSITION_PERMISSIONS = [
    'tariff.approve', 'billing_cycle.approve', 'billing_cycle.cancel', 'billing_cycle.lock', 'invoice.approve', 'invoice.issue', 'invoice.void',
    'credit_note.approve', 'credit_note.void', 'tariff.retro',
    'installation.approve', 'installation.cancel', 'installation.default', 'installation.waive',
];

/** Those of payments (V7.71). */
const PAYMENT_TRANSITION_PERMISSIONS = ['payment.reverse', 'payment.refund', 'invoice.write_off'];

/**
 * @return list<string>
 */
function permissionsOfRole(string $role): array
{
    return DB::table('role_permissions')
        ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->where('roles.code', $role)
        ->orderBy('permissions.code')
        ->pluck('permissions.code')
        ->all();
}

describe('permission catalogue', function () {
    it('holds the permissions the status transitions name and those of Phase 4', function () {
        // Arrange
        $named = DB::table('status_transitions')->whereNotNull('permission_code')->distinct()->pluck('permission_code')->all();
        $expected = array_values(array_unique([...$named, ...PAGE_PERMISSIONS]));
        sort($expected);

        // Act
        $seeded = DB::table('permissions')->orderBy('code')->pluck('code')->all();

        // Assert
        expect($seeded)->toHaveCount(83)->toBe($expected);
    });

    it('describes every permission', function () {
        // Arrange: the catalogue is seeded

        // Act
        $undescribed = DB::table('permissions')->where(fn ($query) => $query->whereNull('description')->orWhere('description', ''))->count();

        // Assert
        expect($undescribed)->toBe(0);
    });

    it('refuses a transition that names an unknown permission', function () {
        // Arrange
        $transition = DB::table('status_transitions')->where('permission_code', 'invoice.issue')->value('id');

        // Act & Assert
        expect(fn () => DB::table('status_transitions')->where('id', $transition)->update(['permission_code' => 'invoice.print_money']))
            ->toThrow(QueryException::class, 'fk_status_transitions_permission_code');
    });

    it('keeps a transition without a permission', function () {
        // Arrange
        $transition = DB::table('status_transitions')->where('permission_code', 'invoice.issue')->value('id');

        // Act
        DB::table('status_transitions')->where('id', $transition)->update(['permission_code' => null]);

        // Assert
        expect(DB::table('status_transitions')->where('id', $transition)->value('permission_code'))->toBeNull();
    });
});

describe('system roles', function () {
    it('holds one role per actor and the scope it works in', function () {
        // Arrange: the roles are seeded (the tests add one per scope)

        // Act
        $roles = DB::table('roles')->whereNotLike('code', '%.test_role')->orderBy('code')->pluck('scope', 'code')->all();

        // Assert
        expect($roles)->toBe([
            'building.caretaker' => 'building',
            'building.manager' => 'building',
            'organization.admin' => 'organization',
            'organization.vendor_staff' => 'organization',
            'platform.super_admin' => 'platform',
        ]);
    });

    it('names every role', function () {
        // Arrange: the roles are seeded

        // Act
        $unnamed = DB::table('roles')->where('name', '')->count();

        // Assert
        expect($unnamed)->toBe(0);
    });
});

describe('the role matrix (D62-3)', function () {
    it('gives each role exactly its permissions', function (string $role, array $expected) {
        // Arrange
        sort($expected);

        // Act
        $held = permissionsOfRole($role);

        // Assert
        expect($held)->toBe($expected);
    })->with([
        'super admin' => ['platform.super_admin', [
            'organization.view', 'organization.create', 'role.view', 'platform_role.assign', 'platform.organization_switch', 'membership.view',
            'platform.two_factor_reset', 'platform.catalogue.manage', 'platform.license.manage', 'platform.subscription.manage', 'platform.subscription.view',
            'platform.organization_directory', 'recycle_bin.view', 'recycle_bin.restore', 'audit.view',
            'building.view', 'flat.view', 'setup.view', 'building_access.view', 'building_membership.view', 'customer.view',
            'occupancy.view', 'ownership.view', 'subscription.view', 'membership.assign_role',
            'meter.view', 'reading.view', 'reconciliation.view', 'gas_supply.view', 'tariff.view', 'billing.view',
        ]],
        'organization admin' => ['organization.admin', [
            'organization.view', 'organization.update',
            'membership.view', 'membership.invite', 'membership.update', 'membership.assign_role',
            'role.view',
            'building_access.view', 'building_access.grant', 'building_access.revoke',
            'building_membership.view', 'building_membership.assign',
            'subscription.view', 'recycle_bin.view', 'recycle_bin.restore', 'audit.view',
            'building.view', 'building.create', 'building.update', 'flat.view', 'flat.manage', 'customer.view', 'customer.manage',
            'occupancy.view', 'occupancy.manage', 'ownership.view', 'ownership.manage', 'setup.view', 'setup.manage',
            'meter.view', 'meter.manage', 'reading.view', 'reading.submit', 'reading_period.manage', 'reconciliation.view',
            'meter_reading.approve', 'meter_reading.revise', 'reading_period.approve', 'reading_period.lock', 'reading_period.cancel',
            'reconciliation.review', 'gas_supply.view', 'gas_supply.record', 'gas_supply.verify', 'gas_supply.cancel', 'supply_change.verify',
            'tariff.view', 'tariff.manage', 'billing.view', 'billing.manage', 'payment.record', 'ledger.close', 'payment_gateway.manage', ...BILLING_TRANSITION_PERMISSIONS, ...PAYMENT_TRANSITION_PERMISSIONS,
        ]],
        'gas vendor staff' => ['organization.vendor_staff', [
            'organization.view', 'membership.view', 'role.view', 'building_access.view', 'building_membership.view',
            'building.view', 'flat.view', 'customer.view', 'occupancy.view',
            'meter.view', 'reading.view', 'reconciliation.view', 'gas_supply.view', 'tariff.view', 'billing.view',
        ]],
        'building manager' => ['building.manager', [
            'organization.view', 'building_membership.view', 'building_membership.assign',
            'building.view', 'flat.view', 'flat.manage', 'customer.view', 'customer.manage',
            'occupancy.view', 'occupancy.manage', 'ownership.view', 'setup.view', 'setup.manage',
            'meter.view', 'meter.manage', 'reading.view', 'reading.submit', 'reading_period.manage', 'reconciliation.view',
            'meter_reading.approve', 'reading_period.approve', 'reconciliation.review', 'gas_supply.view', 'gas_supply.record',
            'tariff.view', 'tariff.manage', 'billing.view', 'billing.manage', 'payment.record',
        ]],
        'caretaker' => ['building.caretaker', [
            'organization.view', 'building.view', 'flat.view', 'setup.view', 'meter.view', 'reading.view', 'reading.submit',
        ]],
    ]);

    it('gives the super admin no write inside an organization but roles (D82)', function () {
        // Arrange
        $organizationWrites = ['organization.update', 'membership.invite', 'membership.update',
            'building_access.grant', 'building_access.revoke', 'building_membership.assign',
            'building.create', 'building.update', 'flat.manage', 'customer.manage', 'occupancy.manage', 'ownership.manage', 'setup.manage',
            'meter.manage', 'reading.submit', 'reading_period.manage', 'gas_supply.record', 'tariff.manage', 'billing.manage', 'payment.record', 'ledger.close', 'payment_gateway.manage', ...METERING_TRANSITION_PERMISSIONS, ...GAS_SUPPLY_TRANSITION_PERMISSIONS, ...BILLING_TRANSITION_PERMISSIONS];

        // Act
        $held = permissionsOfRole('platform.super_admin');

        // Assert
        expect(array_intersect($held, $organizationWrites))->toBe([]);
    });

    it('gives the super admin every view code (D82)', function () {
        // Arrange
        $viewCodes = DB::table('permissions')->whereLike('code', '%.view')->orderBy('code')->pluck('code')->all();

        // Act
        $held = permissionsOfRole('platform.super_admin');

        // Assert
        expect(array_values(array_diff($viewCodes, $held)))->toBe([]);
    });

    it('gives no role a transition permission of a later phase yet', function () {
        // Arrange: the membership transitions name page codes (V7.32); metering's and gas supply's are given in Phase 7 (D83, V7.58), the approval of rates in V7.61, of cycles and invoices in V7.62, payments in V7.71
        $transitionPermissions = DB::table('status_transitions')->whereNotNull('permission_code')
            ->whereNotIn('permission_code', [...PAGE_PERMISSIONS, ...METERING_TRANSITION_PERMISSIONS, ...GAS_SUPPLY_TRANSITION_PERMISSIONS, ...BILLING_TRANSITION_PERMISSIONS, ...PAYMENT_TRANSITION_PERMISSIONS])->distinct()->pluck('permission_code');

        // Act
        $granted = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereIn('permissions.code', $transitionPermissions)
            ->count();

        // Assert
        expect($granted)->toBe(0);
    });
});
