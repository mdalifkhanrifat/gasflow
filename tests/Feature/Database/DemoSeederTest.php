<?php

/**
 * The demo data (D53-4, D70): only for local development, and written by the
 * real users in their organizations' context under row-level security, so
 * every database rule holds for it as for the API.
 */

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\TestRecords;

/**
 * The demo super admin, already there (the first-super-admin service makes
 * it on a fresh database; the test database has its fixture super admin).
 */
function demoSuperAdmin(): int
{
    $id = User::factory()->create(['email' => DemoSeeder::SUPER_ADMIN, 'name' => 'Demo Super Admin'])->id;
    DB::table('platform_user_roles')->insert(['user_id' => $id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

    return $id;
}

function seedDemo(): void
{
    Notification::fake();
    useAppRole();
    test()->seed(DemoSeeder::class);
    DB::statement('RESET ROLE');
}

function demoUserId(string $email): int
{
    return (int) DB::table('users')->where('email', $email)->value('id');
}

describe('the demo data', function () {
    it('is refused outside local development', function () {
        // Arrange
        demoSuperAdmin();
        app()->detectEnvironment(fn () => 'production');

        // Act & Assert
        try {
            expect(fn () => app(DemoSeeder::class)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'for local development only');
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    });

    it('makes the two organizations with their admins joined', function () {
        // Arrange
        demoSuperAdmin();

        // Act
        seedDemo();

        // Assert
        $admins = DB::table('organization_memberships')
            ->join('organizations', 'organizations.id', '=', 'organization_memberships.organization_id')
            ->join('membership_roles', 'membership_roles.membership_id', '=', 'organization_memberships.id')
            ->join('roles', 'roles.id', '=', 'membership_roles.role_id')
            ->where('roles.code', 'organization.admin')
            ->whereIn('organizations.code', ['DEMO-PADMA', 'DEMO-MEGHNA'])
            ->orderBy('organizations.code')
            ->pluck('organization_memberships.status', 'organizations.code')->all();
        expect($admins)->toBe(['DEMO-MEGHNA' => 'active', 'DEMO-PADMA' => 'active']);
    });

    it('writes the organizations as the super admin and the grant as the owner\'s admin', function () {
        // Arrange
        $superId = demoSuperAdmin();

        // Act
        seedDemo();

        // Assert
        $grant = DB::table('building_access_grants')
            ->join('buildings', 'buildings.id', '=', 'building_access_grants.building_id')
            ->where('buildings.code', 'PTA')->first(['building_access_grants.*']);
        expect(DB::table('organizations')->where('code', 'DEMO-PADMA')->value('created_by'))->toBe($superId)
            ->and([$grant?->granted_by, $grant?->access_role, $grant?->status])->toBe([demoUserId('demo-owner@gasflow.local'), 'gas_vendor', 'active']);
    });

    it('places each organization\'s people by its own admin', function () {
        // Arrange
        demoSuperAdmin();

        // Act
        seedDemo();

        // Assert
        $placements = DB::table('building_memberships')
            ->join('buildings', 'buildings.id', '=', 'building_memberships.building_id')
            ->join('organization_memberships', 'organization_memberships.id', '=', 'building_memberships.organization_membership_id')
            ->join('users', 'users.id', '=', 'organization_memberships.user_id')
            ->orderBy('users.email')->orderBy('buildings.code')
            ->get(['users.email', 'buildings.code', 'building_memberships.granted_by'])
            ->map(fn ($row) => [$row->email, $row->code, $row->granted_by])->all();
        expect($placements)->toBe([
            ['demo-caretaker@gasflow.local', 'PTA', demoUserId('demo-owner@gasflow.local')],
            ['demo-caretaker@gasflow.local', 'PTB', demoUserId('demo-owner@gasflow.local')],
            ['demo-reader@gasflow.local', 'PTA', demoUserId('demo-vendor@gasflow.local')],
        ]);
    });

    it('lets every demo account sign in with the demo password', function () {
        // Arrange
        demoSuperAdmin();

        // Act
        seedDemo();

        // Assert
        $users = User::query()->where('email', 'like', 'demo-%@gasflow.local')->where('email', '!=', DemoSeeder::SUPER_ADMIN)->get();
        expect($users)->toHaveCount(4)
            ->and($users->every(fn (User $user): bool => $user->status === 'active' && Hash::check(DemoSeeder::PASSWORD, $user->password)))->toBeTrue();
    });

    it('turns on two-factor sign-in for the admins with the demo secret', function () {
        // Arrange
        demoSuperAdmin();

        // Act
        seedDemo();

        // Assert
        $admin = User::query()->where('email', 'demo-owner@gasflow.local')->firstOrFail();
        expect($admin->two_factor_confirmed_at)->not->toBeNull()
            ->and(decrypt($admin->two_factor_secret))->toBe(DemoSeeder::TWO_FACTOR_SECRET);
    });

    it('is written once', function () {
        // Arrange
        demoSuperAdmin();
        seedDemo();

        // Act
        seedDemo();

        // Assert
        expect(DB::table('organizations')->where('code', 'DEMO-PADMA')->count())->toBe(1);
    });
});
