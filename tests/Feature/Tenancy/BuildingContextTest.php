<?php

/**
 * Inside its organization a request may work in one building: chosen by the
 * user, kept in the server session, checked again on every request against
 * the buildings the organization may access (its own, or an active grant in
 * force today) where the user holds a permission (an organization role, or a
 * building role there; D62-3).
 */

use App\Models\Buildings\Building;
use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * A member of a new organization with an organization role (so they work in
 * all its buildings), with the organization's id.
 *
 * @return array{User, int}
 */
function buildingContextMember(): array
{
    $organizationId = TestRecords::organization();
    $user = User::factory()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), 'organization.vendor_staff');

    return [$user, $organizationId];
}

/**
 * A member of a new organization with no organization role, with the
 * organization's id and the membership's.
 *
 * @return array{User, int, int}
 */
function buildingOnlyMember(): array
{
    $organizationId = TestRecords::organization();
    $user = User::factory()->create();

    return [$user, $organizationId, TestRecords::membership($organizationId, $user->id)];
}

function chooseBuildingInSession(int $organizationId, int $buildingId): void
{
    test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => $buildingId]]);
}

function contextBuildingOf(User $user): ?string
{
    return test()->actingAs($user)->getJson('/api/v1/tenancy/context')->assertOk()->json('data.building.id');
}

function buildingPublicId(int $buildingId): string
{
    return (string) DB::table('buildings')->where('id', $buildingId)->value('public_id');
}

describe('resolving the building', function () {
    it('works in the chosen building of the organization', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $buildingId = TestRecords::building($organizationId);
        $publicId = buildingPublicId($buildingId);
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBe($publicId);
    });

    it('covers all buildings without a choice', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        TestRecords::building($organizationId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBeNull();
    });

    it('works in a building the organization holds an active grant for', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $buildingId = TestRecords::building();
        TestRecords::accessGrant($buildingId, $organizationId);
        $publicId = buildingPublicId($buildingId);
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBe($publicId);
    });

    it('drops a building of another organization', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        chooseBuildingInSession($organizationId, TestRecords::building());
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBeNull();
    });

    it('drops a building once its grant has ended', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $buildingId = TestRecords::building();
        TestRecords::accessGrant($buildingId, $organizationId, [
            'valid_from' => today()->subMonth()->toDateString(),
            'valid_to' => today()->subDay()->toDateString(),
        ]);
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBeNull();
    });

    it('drops a building that is not available', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $buildingId = TestRecords::building($organizationId, ['status' => 'suspended']);
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBeNull();
    });

    it('forgets a dropped building in the session', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        chooseBuildingInSession($organizationId, TestRecords::building());
        useAppRole();

        // Act
        contextBuildingOf($user);

        // Assert
        expect(session(TenantChoice::SESSION_KEY))->toBe(['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => null]);
    });

    it('works in the building of a building role', function () {
        // Arrange
        [$user, $organizationId, $membershipId] = buildingOnlyMember();
        $buildingId = TestRecords::building($organizationId);
        TestRecords::buildingRole($membershipId, $buildingId, 'building.caretaker');
        $publicId = buildingPublicId($buildingId);
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBe($publicId);
    });

    it('drops a building where the user holds no permission', function () {
        // Arrange
        [$user, $organizationId, $membershipId] = buildingOnlyMember();
        TestRecords::buildingRole($membershipId, TestRecords::building($organizationId), 'building.caretaker');
        chooseBuildingInSession($organizationId, TestRecords::building($organizationId));
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBeNull();
    });

    it('drops a building once the building role ends', function () {
        // Arrange
        [$user, $organizationId, $membershipId] = buildingOnlyMember();
        $buildingId = TestRecords::building($organizationId);
        $buildingMembershipId = TestRecords::buildingRole($membershipId, $buildingId, 'building.caretaker');
        DB::table('building_memberships')->where('id', $buildingMembershipId)->update(['status' => 'suspended']);
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $building = contextBuildingOf($user);

        // Assert
        expect($building)->toBeNull();
    });

    it('does not carry a building into another organization', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $otherId = TestRecords::organization();
        TestRecords::membership($otherId, $user->id);
        $buildingId = TestRecords::building($organizationId);
        TestRecords::accessGrant($buildingId, $otherId);
        $otherPublicId = (string) DB::table('organizations')->where('id', $otherId)->value('public_id');
        chooseBuildingInSession($organizationId, $buildingId);
        useAppRole();

        // Act
        $this->actingAs($user)->putJson('/api/v1/tenancy/organization', ['organization' => $otherPublicId])->assertNoContent();

        // Assert
        expect(session(TenantChoice::SESSION_KEY))->toBe(['organization_id' => $otherId, 'building_id' => null, 'switched_into' => null]);
    });
});

describe('choosing a building', function () {
    it('works in it from the next request', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $buildingId = TestRecords::building($organizationId);
        $publicId = buildingPublicId($buildingId);
        useAppRole();

        // Act
        $this->actingAs($user)->putJson('/api/v1/tenancy/building', ['building' => $publicId])->assertNoContent();

        // Assert
        expect(session(TenantChoice::SESSION_KEY))->toBe(['organization_id' => $organizationId, 'building_id' => $buildingId, 'switched_into' => null]);
    });

    it('refuses a building of another organization', function () {
        // Arrange
        [$user] = buildingContextMember();
        $publicId = buildingPublicId(TestRecords::building());
        useAppRole();

        // Act
        $response = $this->actingAs($user)->putJson('/api/v1/tenancy/building', ['building' => $publicId]);

        // Assert
        $response->assertJsonValidationErrors(['building' => 'এই ভবনটি আপনার প্রতিষ্ঠানে পাওয়া যায় না।']);
    });

    it('refuses a building where the user holds no permission', function () {
        // Arrange
        [$user, $organizationId, $membershipId] = buildingOnlyMember();
        TestRecords::buildingRole($membershipId, TestRecords::building($organizationId), 'building.manager');
        $publicId = buildingPublicId(TestRecords::building($organizationId));
        useAppRole();

        // Act
        $response = $this->actingAs($user)->putJson('/api/v1/tenancy/building', ['building' => $publicId]);

        // Assert
        $response->assertJsonValidationErrors(['building' => 'এই ভবনটি আপনার প্রতিষ্ঠানে পাওয়া যায় না।']);
    });

    it('refuses a building that is not available', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $publicId = buildingPublicId(TestRecords::building($organizationId, ['status' => 'archived']));
        useAppRole();

        // Act
        $response = $this->actingAs($user)->putJson('/api/v1/tenancy/building', ['building' => $publicId]);

        // Assert
        $response->assertJsonValidationErrors('building');
    });

    it('needs an organization first', function () {
        // Arrange
        $user = User::factory()->create();
        $publicId = buildingPublicId(TestRecords::building());
        useAppRole();

        // Act
        $response = $this->actingAs($user)->putJson('/api/v1/tenancy/building', ['building' => $publicId]);

        // Assert
        $response->assertJsonValidationErrors(['building' => 'আগে একটি প্রতিষ্ঠান বেছে নিন।']);
    });

    it('goes back to all buildings with none', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        chooseBuildingInSession($organizationId, TestRecords::building($organizationId));
        useAppRole();

        // Act
        $this->actingAs($user)->putJson('/api/v1/tenancy/building', ['building' => null])->assertNoContent();

        // Assert
        expect(session(TenantChoice::SESSION_KEY))->toBe(['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => null]);
    });
});

describe('buildings an organization may access', function () {
    it('are its own and those under an active grant, also past row-level security', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $ownId = TestRecords::building($organizationId);
        $grantedId = TestRecords::building();
        TestRecords::accessGrant($grantedId, $organizationId);
        TestRecords::building();

        // Act
        $ids = Building::query()->accessibleBy($organizationId)->orderBy('id')->pluck('id')->all();

        // Assert
        expect($ids)->toBe([$ownId, $grantedId]);
    });
});

describe('the buildings to choose from', function () {
    it('are the organization\'s buildings for a member with an organization role', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        TestRecords::building($organizationId, ['name' => 'Lake View']);
        TestRecords::building($organizationId, ['name' => 'Green Residency']);
        TestRecords::building();
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        useAppRole();

        // Act
        $names = array_column($this->actingAs($user)->getJson('/api/v1/tenancy/buildings')->assertOk()->json('data'), 'name');

        // Assert
        expect($names)->toBe(['Green Residency', 'Lake View']);
    });

    it('are only the buildings of a building role', function () {
        // Arrange
        [$user, $organizationId, $membershipId] = buildingOnlyMember();
        $ownBuildingId = TestRecords::building($organizationId, ['name' => 'Mine']);
        TestRecords::building($organizationId, ['name' => 'Not mine']);
        TestRecords::buildingRole($membershipId, $ownBuildingId, 'building.caretaker');
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        useAppRole();

        // Act
        $names = array_column($this->actingAs($user)->getJson('/api/v1/tenancy/buildings')->json('data'), 'name');

        // Assert
        expect($names)->toBe(['Mine']);
    });

    it('include a building of an active grant', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        $grantedId = TestRecords::building(null, ['name' => 'Granted']);
        TestRecords::accessGrant($grantedId, $organizationId);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);

        // Act
        $names = array_column($this->actingAs($user)->getJson('/api/v1/tenancy/buildings')->json('data'), 'name');

        // Assert
        expect($names)->toBe(['Granted']);
    });

    it('tell the own buildings from the granted ones', function () {
        // Arrange
        [$user, $organizationId] = buildingContextMember();
        TestRecords::building($organizationId, ['name' => 'Own']);
        TestRecords::accessGrant(TestRecords::building(null, ['name' => 'Granted']), $organizationId);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);

        // Act
        $buildings = $this->actingAs($user)->getJson('/api/v1/tenancy/buildings')->json('data');

        // Assert
        expect(array_column($buildings, 'owned', 'name'))->toBe(['Granted' => false, 'Own' => true]);
    });

    it('are none without an organization', function () {
        // Arrange
        $user = User::factory()->create();
        TestRecords::building();

        // Act
        $buildings = $this->actingAs($user)->getJson('/api/v1/tenancy/buildings')->json('data');

        // Assert
        expect($buildings)->toBe([]);
    });
});
