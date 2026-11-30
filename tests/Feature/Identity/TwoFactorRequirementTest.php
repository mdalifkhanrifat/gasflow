<?php

/**
 * Which users must sign in with a second factor (D63 Q2, D58 Q5): the
 * roles marked requires_mfa, held as an active platform role or in any
 * working membership, asked through app_current_user_requires_mfa().
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * Whether the given user must use two-factor, asked as that user under the
 * runtime role (no organization context: the requirement follows the user).
 */
function requiresTwoFactor(int $userId): bool
{
    setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
    useAppRole();

    return (bool) DB::scalar('select app_current_user_requires_mfa()');
}

/**
 * A user who is a member of a new organization with the given role.
 *
 * @return array{user: int, organization: int, membership: int}
 */
function memberWithRole(string $role): array
{
    $organizationId = TestRecords::organization();
    $userId = TestRecords::user();
    $membershipId = TestRecords::membership($organizationId, $userId);
    TestRecords::membershipRole($membershipId, $role);

    return ['user' => $userId, 'organization' => $organizationId, 'membership' => $membershipId];
}

describe('roles that require two-factor', function () {
    it('are the platform super admin and the organization admin', function () {
        // Arrange: migration 000106 has run

        // Act
        $codes = DB::table('roles')->where('requires_mfa', true)->orderBy('code')->pluck('code')->all();

        // Assert
        expect($codes)->toBe(['organization.admin', 'platform.super_admin']);
    });

    it('cannot be changed at runtime', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('roles')->where('code', 'organization.admin')->update(['requires_mfa' => false]))
            ->toThrow(Exception::class, 'permission denied for table roles');
    });
});

describe('a user who must use two-factor', function () {
    it('holds the platform super admin role', function () {
        // Arrange
        $userId = TestRecords::user();
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId('platform.super_admin')]);

        // Act
        $required = requiresTwoFactor($userId);

        // Assert
        expect($required)->toBeTrue();
    });

    it('is an organization admin in any organization, without its context', function () {
        // Arrange
        $world = memberWithRole('organization.admin');

        // Act
        $required = requiresTwoFactor($world['user']);

        // Assert
        expect($required)->toBeTrue();
    });
});

describe('no requirement for a user who', function () {
    it('is gas vendor staff', function () {
        // Arrange
        $world = memberWithRole('organization.vendor_staff');

        // Act
        $required = requiresTwoFactor($world['user']);

        // Assert
        expect($required)->toBeFalse();
    });

    it('holds only building roles', function (string $role) {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = TestRecords::user();
        TestRecords::buildingRole(TestRecords::membership($organizationId, $userId), TestRecords::building($organizationId), $role);

        // Act
        $required = requiresTwoFactor($userId);

        // Assert
        expect($required)->toBeFalse();
    })->with(['building.manager', 'building.caretaker']);

    it('holds a platform role without the requirement', function () {
        // Arrange
        $userId = TestRecords::user();
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::role('platform')]);

        // Act
        $required = requiresTwoFactor($userId);

        // Assert
        expect($required)->toBeFalse();
    });

    it('has a platform role that is switched off', function () {
        // Arrange
        $userId = TestRecords::user();
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        DB::table('platform_user_roles')->where('user_id', $userId)->update(['is_active' => false]);

        // Act
        $required = requiresTwoFactor($userId);

        // Assert
        expect($required)->toBeFalse();
    });

    it('has an admin role that is switched off', function () {
        // Arrange
        $world = memberWithRole('organization.admin');
        DB::table('membership_roles')->where('membership_id', $world['membership'])->update(['is_active' => false]);

        // Act
        $required = requiresTwoFactor($world['user']);

        // Assert
        expect($required)->toBeFalse();
    });

    it('is an admin through a membership that does not work', function (string $table, array $change) {
        // Arrange
        $world = memberWithRole('organization.admin');
        $key = $table === 'organizations' ? ['id' => $world['organization']] : ['id' => $world['membership']];
        DB::table($table)->where($key)->update($change);

        // Act
        $required = requiresTwoFactor($world['user']);

        // Assert
        expect($required)->toBeFalse();
    })->with([
        'membership switched off' => ['organization_memberships', ['is_active' => false]],
        'organization switched off' => ['organizations', ['is_active' => false]],
    ]);

    it('is an admin only invited', function () {
        // Arrange
        $userId = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership(TestRecords::organization(), $userId, 'invited'), 'organization.admin');

        // Act
        $required = requiresTwoFactor($userId);

        // Assert
        expect($required)->toBeFalse();
    });

    it('is switched off', function () {
        // Arrange
        $world = memberWithRole('organization.admin');
        DB::table('users')->where('id', $world['user'])->update(['is_active' => false]);

        // Act
        $required = requiresTwoFactor($world['user']);

        // Assert
        expect($required)->toBeFalse();
    });

    it('is not signed in', function () {
        // Arrange
        memberWithRole('organization.admin');
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();

        // Act
        $required = (bool) DB::scalar('select app_current_user_requires_mfa()');

        // Assert
        expect($required)->toBeFalse();
    });
});
