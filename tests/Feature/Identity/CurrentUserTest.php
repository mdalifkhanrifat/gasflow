<?php

/**
 * GET /api/v1/me: the signed-in user, the organizations they may work in,
 * their platform roles, the permission codes of the request's context and
 * that context (D62). Navigation only: the server checks every action again.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestRecords;

function currentUserOf(User $user): TestResponse
{
    return test()->actingAs($user)->getJson('/api/v1/me')->assertOk();
}

function organizationPublicId(int $organizationId): string
{
    return (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
}

describe('the current user', function () {
    it('is who signed in, without secrets', function () {
        // Arrange
        $user = User::factory()->create(['name' => 'Rahima Akter', 'email' => 'rahima@example.com']);
        useAppRole();

        // Act
        $response = currentUserOf($user);

        // Assert
        expect($response->json('data.user'))->toBe([
            'id' => $user->public_id, 'name' => 'Rahima Akter', 'email' => 'rahima@example.com', 'phone' => null,
            'locale' => null, 'email_verified' => true, 'mfa_enabled' => false, 'mfa_required' => false,
            'recovery_codes_left' => null,
        ]);
    });

    it('tells whether the email is verified', function () {
        // Arrange
        $user = User::factory()->unverified()->create();
        useAppRole();

        // Act
        $verified = currentUserOf($user)->json('data.user.email_verified');

        // Assert
        expect($verified)->toBeFalse();
    });

    it('lists the organizations they may work in, not those they are only invited to', function () {
        // Arrange
        $user = User::factory()->create();
        $firstId = TestRecords::organization(['name' => 'Alpha Gas']);
        $secondId = TestRecords::organization(['name' => 'Beta Towers']);
        TestRecords::membership($secondId, $user->id);
        TestRecords::membership($firstId, $user->id);
        $suspendedId = TestRecords::organization();
        TestRecords::membership($suspendedId, $user->id);
        DB::table('organization_memberships')->where('organization_id', $suspendedId)->update(['status' => 'suspended']);
        $invitedId = TestRecords::organization();
        TestRecords::membership($invitedId, $user->id, 'invited');
        TestRecords::organization();
        $expected = [organizationPublicId($firstId), organizationPublicId($secondId)];
        useAppRole();

        // Act
        $organizations = array_column(currentUserOf($user)->json('data.organizations'), 'id');

        // Assert
        expect($organizations)->toBe($expected);
    });

    it('shows what they may do in their organization', function () {
        // Arrange
        $user = User::factory()->create();
        $organizationId = TestRecords::organization();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), 'organization.vendor_staff');
        useAppRole();

        // Act
        $response = currentUserOf($user);

        // Assert
        expect([$response->json('data.permissions'), $response->json('data.tenancy.organization.id')])->toBe([
            ['billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view', 'gas_supply.view', 'membership.view', 'meter.view', 'occupancy.view', 'organization.view', 'reading.view', 'reconciliation.view', 'role.view', 'tariff.view'],
            organizationPublicId($organizationId),
        ]);
    });

    it('adds what they may do in the chosen building', function () {
        // Arrange
        $user = User::factory()->create();
        $organizationId = TestRecords::organization();
        $buildingId = TestRecords::building($organizationId);
        TestRecords::buildingRole(TestRecords::membership($organizationId, $user->id), $buildingId, 'building.manager');
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => $buildingId]]);
        useAppRole();

        // Act
        $permissions = currentUserOf($user)->json('data.permissions');

        // Assert
        expect($permissions)->toBe([
            'billing.manage', 'billing.view', 'building.view', 'building_membership.assign', 'building_membership.view', 'customer.manage', 'customer.view', 'flat.manage',
            'flat.view', 'gas_supply.record', 'gas_supply.view', 'meter.manage', 'meter.view', 'meter_reading.approve', 'occupancy.manage', 'occupancy.view', 'organization.view',
            'ownership.view', 'payment.record', 'reading.submit', 'reading.view', 'reading_period.approve', 'reading_period.manage', 'reconciliation.review',
            'reconciliation.view', 'setup.manage', 'setup.view', 'tariff.manage', 'tariff.view',
        ]);
    });

    it('says whether they take readings in any building, before one is chosen', function (?string $role, bool $takes) {
        // Arrange
        $user = User::factory()->create();
        $organizationId = TestRecords::organization();
        $membershipId = TestRecords::membership($organizationId, $user->id);
        $role === null ?: TestRecords::buildingRole($membershipId, TestRecords::building($organizationId), $role);
        useAppRole();

        // Act
        $response = test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]])
            ->actingAs($user)->getJson('/api/v1/me');

        // Assert
        $response->assertOk()->assertJsonPath('data.takes_readings', $takes);
        expect($response->json('data.permissions'))->not->toContain('reading.submit');
    })->with(['a caretaker' => ['building.caretaker', true], 'a member without such a role' => [null, false]]);

    it('says whether they only take readings', function (array $roles, bool $only) {
        // Arrange
        $user = User::factory()->create();
        $organizationId = TestRecords::organization();
        $membershipId = TestRecords::membership($organizationId, $user->id);
        foreach ($roles as $role) {
            str_starts_with($role, 'building.')
                ? TestRecords::buildingRole($membershipId, TestRecords::building($organizationId), $role)
                : TestRecords::membershipRole($membershipId, $role);
        }
        useAppRole();

        // Act
        $response = test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]])
            ->actingAs($user)->getJson('/api/v1/me');

        // Assert
        $response->assertOk()->assertJsonPath('data.only_takes_readings', $only);
    })->with([
        'a caretaker' => [['building.caretaker'], true],
        'a manager' => [['building.manager'], false],
        'a caretaker here, a manager there' => [['building.caretaker', 'building.manager'], false],
        'vendor staff who are caretaker too' => [['organization.vendor_staff', 'building.caretaker'], false],
        'vendor staff' => [['organization.vendor_staff'], false],
    ]);

    it('may do nothing without an organization context', function () {
        // Arrange
        $user = User::factory()->create();
        foreach ([TestRecords::organization(), TestRecords::organization()] as $organizationId) {
            TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), 'organization.admin');
        }
        useAppRole();

        // Act
        $response = currentUserOf($user);

        // Assert
        expect([$response->json('data.permissions'), $response->json('data.tenancy.organization')])->toBe([[], null]);
    });

    it('shows platform staff their roles, and only reads and gives roles while switched in', function () {
        // Arrange
        $user = User::factory()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        $organizationId = TestRecords::organization();
        $publicId = organizationPublicId($organizationId);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => $publicId]]);
        useAppRole();

        // Act
        $response = currentUserOf($user);

        // Assert
        expect([$response->json('data.platform_roles'), $response->json('data.permissions'), $response->json('data.tenancy.platform_switch')])
            ->toBe([['platform.super_admin'], ['audit.view', 'billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view', 'gas_supply.view', 'membership.assign_role', 'membership.view', 'meter.view', 'occupancy.view', 'organization.view', 'ownership.view', 'platform.catalogue.manage', 'platform.license.manage', 'platform.organization_directory', 'platform.organization_switch', 'platform.subscription.manage', 'platform.subscription.view', 'platform.two_factor_reset', 'reading.view', 'reconciliation.view', 'recycle_bin.view', 'role.view', 'setup.view', 'subscription.view', 'tariff.view'], true]);
    });

    it('leaves out a platform role that is switched off', function () {
        // Arrange
        $user = User::factory()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        DB::table('platform_user_roles')->where('user_id', $user->id)->update(['is_active' => false]);
        useAppRole();

        // Act
        $roles = currentUserOf($user)->json('data.platform_roles');

        // Assert
        expect($roles)->toBe([]);
    });

    it('is only for a signed-in user', function () {
        // Arrange
        useAppRole();

        // Act
        $response = $this->getJson('/api/v1/me');

        // Assert
        $response->assertUnauthorized();
    });
});
