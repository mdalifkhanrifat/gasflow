<?php

/**
 * The integrity lookups of V7.27 (owner decision D59): the user id for an
 * email at sign-in, and whether the context user is a platform super admin;
 * and of V7.29 (D61): whether the context user holds any platform role, and
 * the organization platform staff switch into. Called by the runtime role,
 * like the app does.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * Gives the user a platform role (the seeded super admin role by default).
 */
function grantPlatformRole(int $userId, string $code = 'platform.super_admin'): void
{
    $roleId = $code === 'platform.super_admin'
        ? (int) DB::table('roles')->where('code', $code)->value('id')
        : TestRecords::role('platform');

    DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => $roleId]);
}

function isPlatformAdmin(?int $userId): bool
{
    setDatabaseContext(['user_id' => $userId ?? '']);
    useAppRole();

    return (bool) DB::scalar('select app_current_user_is_platform_admin()');
}

describe('the user id for an email', function () {
    it('finds the user whatever the spelling, without a context', function () {
        // Arrange
        $user = User::factory()->create(['email' => 'rahim@example.com']);
        useAppRole();

        // Act
        $id = DB::scalar('select auth_user_id_for_email(?)', ['  Rahim@Example.COM ']);

        // Assert
        expect($id)->toBe($user->id);
    });

    it('finds nobody for an unknown email', function () {
        // Arrange
        User::factory()->create(['email' => 'rahim@example.com']);
        useAppRole();

        // Act
        $id = DB::scalar('select auth_user_id_for_email(?)', ['karim@example.com']);

        // Assert
        expect($id)->toBeNull();
    });

    it('finds nobody for a deleted user', function () {
        // Arrange
        User::factory()->create(['email' => 'rahim@example.com'])->delete();
        useAppRole();

        // Act
        $id = DB::scalar('select auth_user_id_for_email(?)', ['rahim@example.com']);

        // Assert
        expect($id)->toBeNull();
    });
});

describe('the platform admin check', function () {
    it('is true for an active super admin', function () {
        // Arrange
        $user = User::factory()->create();
        grantPlatformRole($user->id);

        // Act & Assert
        expect(isPlatformAdmin($user->id))->toBeTrue();
    });

    it('is false for a user without a platform role', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(isPlatformAdmin($user->id))->toBeFalse();
    });

    it('is false for another platform role', function () {
        // Arrange
        $user = User::factory()->create();
        grantPlatformRole($user->id, 'platform.support');

        // Act & Assert
        expect(isPlatformAdmin($user->id))->toBeFalse();
    });

    it('is false once the role is switched off', function () {
        // Arrange
        $user = User::factory()->create();
        grantPlatformRole($user->id);
        DB::table('platform_user_roles')->where('user_id', $user->id)->update(['is_active' => false]);

        // Act & Assert
        expect(isPlatformAdmin($user->id))->toBeFalse();
    });

    it('is false for a suspended super admin', function () {
        // Arrange
        $user = User::factory()->suspended()->create();
        grantPlatformRole($user->id);

        // Act & Assert
        expect(isPlatformAdmin($user->id))->toBeFalse();
    });

    it('is false without a context user', function () {
        // Arrange
        grantPlatformRole(User::factory()->create()->id);

        // Act & Assert
        expect(isPlatformAdmin(null))->toBeFalse();
    });
});

/**
 * The organization the context user may switch into, asked by the runtime role.
 */
function switchOrganizationFor(int $userId, string $publicId): ?int
{
    setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
    useAppRole();

    $id = DB::scalar('select platform_switch_organization_id(?)', [$publicId]);

    return $id === null ? null : (int) $id;
}

describe('the organization platform staff switch into (D61)', function () {
    it('is found for a user with any platform role, without a context', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        grantPlatformRole($userId, 'platform.support');
        TestRecords::organization();
        $organizationId = TestRecords::organization();
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');

        // Act
        $found = switchOrganizationFor($userId, $publicId);

        // Assert
        expect($found)->toBe($organizationId);
    });

    it('is found whatever the organization status', function (string $status) {
        // Arrange
        $userId = User::factory()->create()->id;
        grantPlatformRole($userId);
        $organizationId = TestRecords::organization(['status' => $status]);
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');

        // Act
        $found = switchOrganizationFor($userId, $publicId);

        // Assert
        expect($found)->toBe($organizationId);
    })->with(['pending', 'active', 'suspended', 'closed']);

    it('is not found for a user without a platform role', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        $organizationId = TestRecords::organization();
        TestRecords::membership($organizationId, $userId);
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');

        // Act
        $found = switchOrganizationFor($userId, $publicId);

        // Assert
        expect($found)->toBeNull();
    });

    it('is not found once the platform role is switched off', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        grantPlatformRole($userId);
        DB::table('platform_user_roles')->where('user_id', $userId)->update(['is_active' => false]);
        $publicId = (string) DB::table('organizations')->where('id', TestRecords::organization())->value('public_id');

        // Act
        $found = switchOrganizationFor($userId, $publicId);

        // Assert
        expect($found)->toBeNull();
    });

    it('is not found for a deleted organization', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        grantPlatformRole($userId);
        $organizationId = TestRecords::organization();
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
        DB::table('organizations')->where('id', $organizationId)->delete();

        // Act
        $found = switchOrganizationFor($userId, $publicId);

        // Assert
        expect($found)->toBeNull();
    });

    it('is not found for an unknown public id', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        grantPlatformRole($userId);
        TestRecords::organization();

        // Act
        $found = switchOrganizationFor($userId, str_repeat('0', 26));

        // Assert
        expect($found)->toBeNull();
    });
});

describe('whether the context user holds a platform role (D61)', function () {
    it('is true for any active platform role', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        grantPlatformRole($userId, 'platform.support');
        setDatabaseContext(['user_id' => $userId]);
        useAppRole();

        // Act
        $has = DB::scalar('select app_current_user_has_platform_role()');

        // Assert
        expect($has)->toBeTrue();
    });

    it('is false without one', function () {
        // Arrange
        setDatabaseContext(['user_id' => User::factory()->create()->id]);
        useAppRole();

        // Act
        $has = DB::scalar('select app_current_user_has_platform_role()');

        // Assert
        expect($has)->toBeFalse();
    });
});

describe('the organization of a public id (D66, V7.33)', function () {
    it('is found by any signed-in user, past row-level security', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
        setDatabaseContext(['user_id' => TestRecords::user(), 'organization_id' => '']);
        useAppRole();

        // Act
        $found = DB::scalar('select organization_id_for_public_id(?)', [$publicId]);

        // Assert
        expect($found)->toBe($organizationId);
    });

    it('is not found without a user', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();

        // Act
        $found = DB::scalar('select organization_id_for_public_id(?)', [$publicId]);

        // Assert
        expect($found)->toBeNull();
    });

    it('is not found once deleted', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        DB::table('organizations')->where('id', $organizationId)->update(['is_deleted' => true]);
        $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
        setDatabaseContext(['user_id' => TestRecords::user()]);
        useAppRole();

        // Act
        $found = DB::scalar('select organization_id_for_public_id(?)', [$publicId]);

        // Assert
        expect($found)->toBeNull();
    });
});
