<?php

/**
 * The two integrity lookups of V7.27 (owner decision D59): the user id for an
 * email at sign-in, and whether the context user is a platform super admin.
 * Called by the runtime role, like the app does.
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
