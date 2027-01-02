<?php

/**
 * The first admin of an organization (owner decision D65-2, design V7.32):
 * while no invited or active member of the context organization holds
 * membership.invite or membership.assign_role, the platform super admin
 * (organization.create) holds them there too, and only until an admin is
 * invited.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

/**
 * @return list<string>
 */
function heldCodes(): array
{
    $codes = array_map(fn ($row) => $row->code, DB::select('select app_current_user_permissions() as code'));
    sort($codes);

    return $codes;
}

function asSuperAdminIn(?int $organizationId): void
{
    setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => $organizationId ?? '']);
    useAppRole();
}

/**
 * An invited user of the organization holding the given role.
 */
function invitedWithRole(int $organizationId, string $role, string $status = 'invited'): int
{
    $membershipId = TestRecords::membership($organizationId, TestRecords::user(), $status);
    TestRecords::membershipRole($membershipId, $role);

    return $membershipId;
}

describe('the super admin in an organization without an admin', function () {
    it('holds the invitation codes there', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->toContain('membership.invite', 'membership.assign_role')
            ->not->toContain('membership.update');
    });

    it('holds nothing more without an organization context', function () {
        // Arrange
        asSuperAdminIn(null);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->toBe([
            'audit.view', 'billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view',
            'gas_supply.view', 'membership.assign_role', 'membership.view', 'meter.view', 'occupancy.view', 'organization.create', 'organization.view',
            'ownership.view', 'platform.catalogue.manage', 'platform.license.manage', 'platform.organization_directory', 'platform.organization_switch',
            'platform.subscription.manage', 'platform.subscription.view', 'platform.two_factor_reset', 'platform_role.assign', 'reading.view',
            'reconciliation.view', 'recycle_bin.restore', 'recycle_bin.view', 'role.view', 'setup.view', 'subscription.view', 'tariff.view',
        ]);
    });

    it('holds them again once the only admin is revoked', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        invitedWithRole($organizationId, 'organization.admin', 'revoked');
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->toContain('membership.invite');
    });

    it('holds them again once the admin role is taken away', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $membershipId = invitedWithRole($organizationId, 'organization.admin');
        DB::table('membership_roles')->where('membership_id', $membershipId)->update(['is_active' => false]);
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->toContain('membership.invite');
    });

    it('still holds them while only other roles are invited', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        invitedWithRole($organizationId, 'organization.vendor_staff');
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->toContain('membership.invite');
    });

    it('does not hold them in a deleted organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        DB::table('organizations')->where('id', $organizationId)->update(['is_deleted' => true]);
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->not->toContain('membership.invite');
    });
});

describe('the super admin once an admin is there', function () {
    it('no longer invites while the admin is invited, and still gives roles (D82)', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        invitedWithRole($organizationId, 'organization.admin');
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->not->toContain('membership.invite')->toContain('membership.assign_role');
    });

    it('no longer invites once the admin is active', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        invitedWithRole($organizationId, 'organization.admin', 'active');
        asSuperAdminIn($organizationId);

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->not->toContain('membership.invite');
    });
});

describe('a member without organization.create', function () {
    it('holds nothing in an organization without an admin', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = TestRecords::user();
        TestRecords::membership($organizationId, $userId);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
        useAppRole();

        // Act
        $codes = heldCodes();

        // Assert
        expect($codes)->toBe([]);
    });
});

describe('inviting the first admin', function () {
    beforeEach(function () {
        asSuperAdminIn(null);
        $this->organizationId = (int) DB::table('organizations')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'code' => 'FIRST-'.Str::upper(Str::random(5)),
            'name' => 'First Admin Gas',
            'organization_type' => 'gas_vendor',
        ]);
        setDatabaseContext(['organization_id' => $this->organizationId]);
        $this->newUser = fn (): int => (int) DB::table('users')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'name' => 'First Admin',
            'email' => strtolower(Str::random(8)).'@first.test',
            'password' => 'unusable',
            'status' => 'invited',
        ]);
    });

    it('is done by the super admin in one go: user, membership and role', function () {
        // Arrange
        $userId = ($this->newUser)();

        // Act
        $membershipId = (int) DB::table('organization_memberships')->insertGetId([
            'organization_id' => $this->organizationId, 'user_id' => $userId, 'status' => 'invited',
        ]);
        DB::table('membership_roles')->insert(['membership_id' => $membershipId, 'role_id' => TestRecords::roleId('organization.admin')]);

        // Assert
        expect(DB::table('membership_roles')->where('membership_id', $membershipId)->count())->toBe(1);
    });

    it('leaves the super admin no second invitation', function () {
        // Arrange
        $membershipId = (int) DB::table('organization_memberships')->insertGetId([
            'organization_id' => $this->organizationId, 'user_id' => ($this->newUser)(), 'status' => 'invited',
        ]);
        DB::table('membership_roles')->insert(['membership_id' => $membershipId, 'role_id' => TestRecords::roleId('organization.admin')]);

        // Act & Assert
        expect(fn () => ($this->newUser)())
            ->toThrow(QueryException::class, 'users new row: insert needs permission membership.invite');
    });

    it('leaves the super admin no change of the invitation', function () {
        // Arrange
        $membershipId = (int) DB::table('organization_memberships')->insertGetId([
            'organization_id' => $this->organizationId, 'user_id' => ($this->newUser)(), 'status' => 'invited',
        ]);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->where('id', $membershipId)->update(['status' => 'revoked']))
            ->toThrow(QueryException::class, 'update needs permission membership.update');
    });
});

describe('the catalogue', function () {
    it('lends the invitation codes to organization.create only', function () {
        // Arrange: migration 000112 has run

        // Act
        $lent = DB::table('permissions')->whereNotNull('bootstrap_permission_code')->orderBy('code')
            ->pluck('bootstrap_permission_code', 'code')->all();

        // Assert
        expect($lent)->toBe(['membership.assign_role' => 'organization.create', 'membership.invite' => 'organization.create']);
    });

    it('refuses a code lent to itself', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => $owner->table('permissions')->where('code', 'role.view')->update(['bootstrap_permission_code' => 'role.view']))
                ->toThrow(QueryException::class, 'ck_permissions_bootstrap_other');
        } finally {
            $owner->rollBack();
        }
    });
});
