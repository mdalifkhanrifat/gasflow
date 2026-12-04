<?php

/**
 * Where an organization's own people work, through the API (Tenancy &
 * Building Access): placements listed (building_membership.view), a member
 * placed in a building with building roles, roles changed and a placement
 * ended (building_membership.assign in that building). Another
 * organization's people are out of reach (D68-1). Under row-level security.
 * A building manager picks the members and building roles to place without
 * membership.view or role.view (D71-3).
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organization = TestRecords::organization();
    $this->building = TestRecords::building($this->organization, ['name' => 'Alpha Tower']);
    $this->otherBuilding = TestRecords::building($this->organization, ['name' => 'Beta Court']);
    $this->admin = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($this->organization, $this->admin->id), 'organization.admin');
    $this->member = User::factory()->create(['name' => 'Rafiq Manager']);
    $this->membership = TestRecords::membership($this->organization, $this->member->id);
    $this->placement = TestRecords::buildingRole($this->membership, $this->building, 'building.manager');
    $this->newcomer = TestRecords::member($this->organization);
});

function placementBuilding(int $buildingId): string
{
    return (string) DB::table('buildings')->where('id', $buildingId)->value('public_id');
}

function actWorkingIn(User $user, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
{
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => $buildingId]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * @return array<string, mixed>
 */
function placementRow(int $id): array
{
    DB::statement('RESET ROLE');

    return (array) DB::table('building_memberships')->where('id', $id)->first();
}

describe('the list', function () {
    it('shows the own people with their building and roles', function () {
        // Arrange
        actWorkingIn($this->admin, $this->organization);

        // Act
        $rows = $this->getJson('/api/v1/tenancy/building-memberships')->assertOk()->json('data');

        // Assert
        expect(array_map(fn ($row) => [$row['user']['name'], $row['building']['name'], $row['roles']], $rows))
            ->toBe([['Rafiq Manager', 'Alpha Tower', ['building.manager']]]);
    });

    it('leaves out another organization\'s people in a shared building', function (bool $rowLevelSecurity) {
        // Arrange
        $grantee = TestRecords::organization();
        TestRecords::accessGrant($this->building, $grantee);
        TestRecords::buildingRole(TestRecords::member($grantee), $this->building, 'building.manager');
        actWorkingIn($this->admin, $this->organization, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $total = $this->getJson('/api/v1/tenancy/building-memberships')->json('meta.total');

        // Assert
        expect($total)->toBe(1);
    })->with(['under row-level security' => [true], 'by the application alone' => [false]]);

    it('is filtered by building', function () {
        // Arrange
        TestRecords::buildingRole($this->newcomer, $this->otherBuilding, 'building.caretaker');
        $filter = placementBuilding($this->otherBuilding);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $buildings = array_column(array_column($this->getJson("/api/v1/tenancy/building-memberships?filter[building]={$filter}")->json('data'), 'building'), 'name');

        // Assert
        expect($buildings)->toBe(['Beta Court']);
    });

    it('shows a building manager the chosen building only', function () {
        // Arrange
        TestRecords::buildingRole($this->newcomer, $this->otherBuilding, 'building.caretaker');
        actWorkingIn($this->member, $this->organization, $this->building);

        // Act
        $buildings = array_column(array_column($this->getJson('/api/v1/tenancy/building-memberships')->assertOk()->json('data'), 'building'), 'name');

        // Assert
        expect($buildings)->toBe(['Alpha Tower']);
    });

    it('is refused to a building manager outside a building', function () {
        // Arrange
        actWorkingIn($this->member, $this->organization);

        // Act
        $response = $this->getJson('/api/v1/tenancy/building-memberships');

        // Assert
        $response->assertForbidden();
    });
});

describe('what a building manager places', function () {
    it('lists the organization\'s active members by name and email only', function () {
        // Arrange
        $suspended = TestRecords::member($this->organization);
        DB::table('organization_memberships')->where('id', $suspended)->update(['status' => 'suspended']);
        actWorkingIn($this->member, $this->organization, $this->building);

        // Act
        $rows = $this->getJson('/api/v1/tenancy/placement-candidates')->assertOk()->json('data');

        // Assert
        expect(array_column($rows, 'id'))->toEqualCanonicalizing([$this->membership, $this->newcomer, (int) DB::table('organization_memberships')->where('user_id', $this->admin->id)->value('id')])
            ->and(array_keys($rows[0]))->toBe(['id', 'name', 'email']);
    });

    it('leaves out another organization\'s members', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::member(TestRecords::organization());
        actWorkingIn($this->member, $this->organization, $this->building, $rowLevelSecurity);

        // Act
        $rows = $this->getJson('/api/v1/tenancy/placement-candidates')->json('data');

        // Assert
        expect($rows)->toHaveCount(3);
    })->with([true, false]);

    it('is refused outside a building where they place people', function () {
        // Arrange
        actWorkingIn($this->member, $this->organization);

        // Act
        $response = $this->getJson('/api/v1/tenancy/placement-candidates');

        // Assert
        $response->assertForbidden();
    });

    it('includes the building roles to place with', function () {
        // Arrange
        actWorkingIn($this->member, $this->organization, $this->building);

        // Act
        $codes = array_column($this->getJson('/api/v1/roles?scope=building')->assertOk()->json('data'), 'code');

        // Assert
        expect($codes)->toContain('building.caretaker', 'building.manager');
    });

    it('does not include the organization roles', function () {
        // Arrange
        actWorkingIn($this->member, $this->organization, $this->building);

        // Act
        $response = $this->getJson('/api/v1/roles?scope=organization');

        // Assert
        $response->assertForbidden();
    });
});

describe('placing a member', function () {
    it('puts an active member in a building with building roles', function () {
        // Arrange
        $building = placementBuilding($this->otherBuilding);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->postJson('/api/v1/tenancy/building-memberships', [
            'building' => $building, 'membership' => $this->newcomer, 'roles' => ['building.caretaker'],
        ]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.roles', ['building.caretaker']);
        $row = placementRow($response->json('data.id'));
        expect([$row['building_id'], $row['status'], $row['granted_by']])->toBe([$this->otherBuilding, 'active', $this->admin->id]);
    });

    it('places an ended member again on the same row', function () {
        // Arrange
        DB::table('building_memberships')->where('id', $this->placement)->update(['status' => 'revoked', 'valid_to' => DB::raw('clock_timestamp()')]);
        $building = placementBuilding($this->building);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->postJson('/api/v1/tenancy/building-memberships', [
            'building' => $building, 'membership' => $this->membership, 'roles' => ['building.manager'],
        ]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.id', $this->placement);
        $row = placementRow($this->placement);
        expect([$row['status'], $row['valid_to']])->toBe(['active', null]);
    });

    it('refuses a member who is not active', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->newcomer)->update(['status' => 'suspended']);
        $building = placementBuilding($this->building);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->postJson('/api/v1/tenancy/building-memberships', [
            'building' => $building, 'membership' => $this->newcomer,
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['membership' => 'শুধু সক্রিয় সদস্যকে ভবনে রাখা যায়।']);
    });

    it('refuses a building the organization may not access', function () {
        // Arrange
        $foreign = placementBuilding(TestRecords::building());
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->postJson('/api/v1/tenancy/building-memberships', ['building' => $foreign, 'membership' => $this->newcomer]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['building' => 'এই ভবনটি আপনার প্রতিষ্ঠানে পাওয়া যায় না।']);
    });

    it('lets a grantee place its own member in the granted building', function () {
        // Arrange
        $grantee = TestRecords::organization();
        TestRecords::accessGrant($this->building, $grantee);
        $granteeAdmin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($grantee, $granteeAdmin->id), 'organization.admin');
        $staff = TestRecords::member($grantee);
        $building = placementBuilding($this->building);
        actWorkingIn($granteeAdmin, $grantee);

        // Act
        $response = $this->postJson('/api/v1/tenancy/building-memberships', ['building' => $building, 'membership' => $staff]);

        // Assert
        $response->assertCreated();
    });

    it('is refused to a building manager in another building', function () {
        // Arrange
        $other = placementBuilding($this->otherBuilding);
        actWorkingIn($this->member, $this->organization, $this->building);

        // Act
        $response = $this->postJson('/api/v1/tenancy/building-memberships', ['building' => $other, 'membership' => $this->newcomer]);

        // Assert
        $response->assertForbidden();
    });
});

describe('a placement', function () {
    it('gets new building roles', function () {
        // Arrange
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->putJson("/api/v1/tenancy/building-memberships/{$this->placement}", ['roles' => ['building.caretaker']]);

        // Assert
        $response->assertOk()->assertJsonPath('data.roles', ['building.caretaker']);
    });

    it('is ended until now', function () {
        // Arrange
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->deleteJson("/api/v1/tenancy/building-memberships/{$this->placement}");

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'revoked');
        expect(placementRow($this->placement)['valid_to'])->not->toBeNull();
    });

    it('is ended once only', function () {
        // Arrange
        DB::table('building_memberships')->where('id', $this->placement)->update(['status' => 'revoked', 'valid_to' => DB::raw('clock_timestamp()')]);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->deleteJson("/api/v1/tenancy/building-memberships/{$this->placement}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => 'এই সদস্য আর এই ভবনে কাজ করেন না।']);
    });

    it('gets no roles once ended', function () {
        // Arrange
        DB::table('building_memberships')->where('id', $this->placement)->update(['status' => 'revoked', 'valid_to' => DB::raw('clock_timestamp()')]);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->putJson("/api/v1/tenancy/building-memberships/{$this->placement}", ['roles' => ['building.caretaker']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['roles']);
    });

    it('is ended after its member was suspended (D69)', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->membership)->update(['status' => 'suspended']);
        actWorkingIn($this->admin, $this->organization);

        // Act
        $response = $this->deleteJson("/api/v1/tenancy/building-memberships/{$this->placement}");

        // Assert
        $response->assertOk();
    });

    it('is not ended by a member without building_membership.assign', function () {
        // Arrange
        $staff = User::factory()->create();
        TestRecords::membershipRole(TestRecords::membership($this->organization, $staff->id), 'organization.vendor_staff');
        actWorkingIn($staff, $this->organization);

        // Act
        $response = $this->deleteJson("/api/v1/tenancy/building-memberships/{$this->placement}");

        // Assert
        $response->assertNotFound();
        expect(placementRow($this->placement)['status'])->toBe('active');
    });
});
