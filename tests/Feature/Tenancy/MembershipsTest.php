<?php

/**
 * The members of an organization through the API (Users & Roles): listed
 * with their roles (membership.view), suspended, restored or revoked
 * (membership.update, along the membership transitions) and given roles
 * (membership.assign_role); never one's own membership. Under row-level
 * security.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Amina Admin']);
    $this->adminMembership = TestRecords::membership($this->organizationId, $this->admin->id);
    TestRecords::membershipRole($this->adminMembership, 'organization.admin');
    $this->member = User::factory()->create(['name' => 'Babul Member', 'email' => 'babul@example.test']);
    $this->membership = TestRecords::membership($this->organizationId, $this->member->id);
    TestRecords::membershipRole($this->membership, 'organization.vendor_staff');
});

function actAsMemberOf(User $user, int $organizationId): void
{
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    useAppRole();
}

/**
 * A super admin who is a member nowhere, switched into the organization.
 */
function actAsStaffSwitchedInto(int $organizationId): void
{
    $staff = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $staff->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
    $publicId = (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
    test()->actingAs($staff)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => $publicId]]);
    useAppRole();
}

function membershipStatus(int $id): string
{
    DB::statement('RESET ROLE');

    return (string) DB::table('organization_memberships')->where('id', $id)->value('status');
}

describe('the list', function () {
    it('shows the members with their roles', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $rows = $this->getJson('/api/v1/tenancy/memberships')->assertOk()->json('data');

        // Assert
        expect(array_map(fn ($row) => [$row['user']['name'], $row['roles']], $rows))
            ->toBe([['Amina Admin', ['organization.admin']], ['Babul Member', ['organization.vendor_staff']]]);
    });

    it('leaves out another organization\'s members', function () {
        // Arrange
        TestRecords::member(TestRecords::organization());
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $total = $this->getJson('/api/v1/tenancy/memberships')->json('meta.total');

        // Assert
        expect($total)->toBe(2);
    });

    it('leaves out another organization\'s members by the application alone', function () {
        // Arrange
        TestRecords::member(TestRecords::organization());
        $this->actingAs($this->admin)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $this->organizationId, 'building_id' => null]]);

        // Act
        $total = $this->getJson('/api/v1/tenancy/memberships')->json('meta.total');

        // Assert
        expect($total)->toBe(2);
    });

    it('is searched by email', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $names = array_column(array_column($this->getJson('/api/v1/tenancy/memberships?search=babul@')->json('data'), 'user'), 'name');

        // Assert
        expect($names)->toBe(['Babul Member']);
    });

    it('is filtered by status', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->membership)->update(['status' => 'suspended']);
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $names = array_column(array_column($this->getJson('/api/v1/tenancy/memberships?filter[status]=suspended')->json('data'), 'user'), 'name');

        // Assert
        expect($names)->toBe(['Babul Member']);
    });

    it('is shown to gas vendor staff (membership.view)', function () {
        // Arrange
        actAsMemberOf($this->member, $this->organizationId);

        // Act
        $response = $this->getJson('/api/v1/tenancy/memberships');

        // Assert
        $response->assertOk();
    });

    it('is refused to a member without membership.view', function () {
        // Arrange
        $plain = User::factory()->create();
        TestRecords::membership($this->organizationId, $plain->id);
        actAsMemberOf($plain, $this->organizationId);

        // Act
        $response = $this->getJson('/api/v1/tenancy/memberships');

        // Assert
        $response->assertForbidden();
    });
});

describe('the status of a member', function () {
    it('is suspended by an admin', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $this->putJson("/api/v1/tenancy/memberships/{$this->membership}", ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');

        // Assert
        expect(membershipStatus($this->membership))->toBe('suspended');
    });

    it('is restored by an admin', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->membership)->update(['status' => 'suspended']);
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $this->putJson("/api/v1/tenancy/memberships/{$this->membership}", ['status' => 'active'])->assertOk();

        // Assert
        expect(membershipStatus($this->membership))->toBe('active');
    });

    it('follows the membership transitions', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->membership)->update(['status' => 'revoked']);
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->membership}", ['status' => 'active']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('lifecycle');
    });

    it('is not the admin\'s own', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->adminMembership}", ['status' => 'suspended']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('membership');
    });

    it('is not changed by a super admin switched in', function () {
        // Arrange
        actAsStaffSwitchedInto($this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->membership}", ['status' => 'suspended']);

        // Assert
        $response->assertForbidden();
    });

    it('is not changed by gas vendor staff', function () {
        // Arrange
        $other = TestRecords::member($this->organizationId);
        actAsMemberOf($this->member, $this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$other}", ['status' => 'suspended']);

        // Assert
        $response->assertForbidden();
    });
});

describe('the roles of a member', function () {
    it('are replaced by an admin', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $this->putJson("/api/v1/tenancy/memberships/{$this->membership}/roles", ['roles' => ['organization.admin']])
            ->assertOk()->assertJsonPath('data.roles', ['organization.admin']);

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('membership_roles')->join('roles', 'roles.id', '=', 'membership_roles.role_id')
            ->where('membership_id', $this->membership)->pluck('roles.code')->all())->toBe(['organization.admin']);
    });

    it('may all be taken', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $this->putJson("/api/v1/tenancy/memberships/{$this->membership}/roles", ['roles' => []])->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('membership_roles')->where('membership_id', $this->membership)->count())->toBe(0);
    });

    it('are organization roles only', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->membership}/roles", ['roles' => ['building.manager']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('roles.0');
    });

    it('are not the admin\'s own', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->adminMembership}/roles", ['roles' => []]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('membership');
    });

    it('are replaced by a super admin switched in (D82)', function () {
        // Arrange
        actAsStaffSwitchedInto($this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->membership}/roles", ['roles' => ['organization.admin']]);

        // Assert
        $response->assertOk()->assertJsonPath('data.roles', ['organization.admin']);
    });

    it('are not given by a super admin in another organization than the one switched into', function () {
        // Arrange
        actAsStaffSwitchedInto(TestRecords::organization());

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$this->membership}/roles", ['roles' => ['organization.admin']]);

        // Assert
        $response->assertNotFound();
    });

    it('are not given by gas vendor staff', function () {
        // Arrange
        $other = TestRecords::member($this->organizationId);
        actAsMemberOf($this->member, $this->organizationId);

        // Act
        $response = $this->putJson("/api/v1/tenancy/memberships/{$other}/roles", ['roles' => ['organization.admin']]);

        // Assert
        $response->assertForbidden();
    });
});

describe('the role catalogue', function () {
    it('lists the organization roles', function () {
        // Arrange
        actAsMemberOf($this->admin, $this->organizationId);

        // Act
        $codes = array_column($this->getJson('/api/v1/roles?scope=organization')->assertOk()->json('data'), 'code');

        // Assert
        expect($codes)->toContain('organization.admin', 'organization.vendor_staff')->not->toContain('building.manager');
    });

    it('needs role.view', function () {
        // Arrange
        $plain = User::factory()->create();
        TestRecords::membership($this->organizationId, $plain->id);
        actAsMemberOf($plain, $this->organizationId);

        // Act
        $response = $this->getJson('/api/v1/roles?scope=organization');

        // Assert
        $response->assertForbidden();
    });
});
