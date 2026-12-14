<?php

/**
 * Reading buildings (D80-6B): a holder of building.view lists and opens the
 * buildings their organization owns or is granted, in any status; a building
 * role shows only its own building. Under row-level security and by the
 * application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

dataset('building layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

/**
 * An organization with two buildings (A-1, B-1), one granted to it (G-1) and one of a stranger (X-1).
 *
 * @return array{organization: int, buildings: array<string, int>}
 */
function buildingsWorld(): array
{
    $organizationId = TestRecords::organization();
    $strangerId = TestRecords::organization();
    $buildings = [
        'A-1' => TestRecords::building($organizationId, ['code' => 'A-1', 'name' => 'Asha Villa', 'city' => 'Dhaka']),
        'B-1' => TestRecords::building($organizationId, ['code' => 'B-1', 'name' => 'Bashundhara Heights', 'city' => 'Khulna']),
        'G-1' => TestRecords::building($strangerId, ['code' => 'G-1', 'name' => 'Granted Tower', 'city' => 'Sylhet']),
        'X-1' => TestRecords::building($strangerId, ['code' => 'X-1', 'name' => 'Stranger House']),
    ];
    TestRecords::accessGrant($buildings['G-1'], $organizationId);

    return ['organization' => $organizationId, 'buildings' => $buildings];
}

/**
 * Signs in a new member of the organization with a role (a building role in
 * the given building), in its context.
 */
function readBuildingsAs(?string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
{
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    if ($buildingId !== null) {
        TestRecords::buildingRole($membershipId, $buildingId, (string) $role);
    } elseif ($role !== null) {
        TestRecords::membershipRole($membershipId, $role);
    }
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

function listedBuildingPublicId(int $id): string
{
    return (string) DB::table('buildings')->where('id', $id)->value('public_id');
}

/**
 * @return list<string> the codes of the listed buildings, in order
 */
function listedBuildings(string $query = ''): array
{
    return array_column(test()->getJson('/api/v1/buildings'.$query)->assertOk()->json('data'), 'code');
}

describe('the list', function () {
    it('shows an organization\'s own and granted buildings, not a stranger\'s', function (bool $rowLevelSecurity) {
        // Arrange
        $world = buildingsWorld();
        readBuildingsAs('organization.admin', $world['organization'], rowLevelSecurity: $rowLevelSecurity);

        // Act
        $rows = test()->getJson('/api/v1/buildings')->assertOk()->json('data');

        // Assert
        expect(array_column($rows, 'owned', 'code'))->toBe(['A-1' => true, 'B-1' => true, 'G-1' => false]);
    })->with('building layers');

    it('shows a building role only its own building', function (bool $rowLevelSecurity) {
        // Arrange
        $world = buildingsWorld();
        readBuildingsAs('building.caretaker', $world['organization'], $world['buildings']['B-1'], $rowLevelSecurity);

        // Act
        $codes = listedBuildings();

        // Assert
        expect($codes)->toBe(['B-1']);
    })->with('building layers');

    it('keeps a suspended building and leaves out a deleted one', function () {
        // Arrange
        $world = buildingsWorld();
        DB::table('buildings')->where('id', $world['buildings']['A-1'])->update(['status' => 'suspended']);
        DB::table('buildings')->where('id', $world['buildings']['B-1'])->update(['is_deleted' => true]);
        readBuildingsAs('organization.admin', $world['organization']);

        // Act
        $codes = listedBuildings();

        // Assert
        expect($codes)->toBe(['A-1', 'G-1']);
    });

    it('is searched, filtered and sorted', function (string $query, array $expected) {
        // Arrange
        $world = buildingsWorld();
        DB::table('buildings')->where('id', $world['buildings']['B-1'])->update(['status' => 'draft']);
        readBuildingsAs('organization.admin', $world['organization']);

        // Act
        $codes = listedBuildings($query);

        // Assert
        expect($codes)->toBe($expected);
    })->with([
        'by place' => ['?search=khul', ['B-1']],
        'by code' => ['?search=g-1', ['G-1']],
        'by status' => ['?filter[status]=draft', ['B-1']],
        'by city, last first' => ['?sort=-city', ['G-1', 'B-1', 'A-1']],
    ]);

    it('is shown to a super admin switched in', function () {
        // Arrange
        $world = buildingsWorld();
        $staff = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $staff->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        $publicId = (string) DB::table('organizations')->where('id', $world['organization'])->value('public_id');
        test()->actingAs($staff)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $world['organization'], 'building_id' => null, 'switched_into' => $publicId]]);
        useAppRole();

        // Act
        $codes = listedBuildings();

        // Assert
        expect($codes)->toBe(['A-1', 'B-1', 'G-1']);
    });

    it('is refused to a member without a role', function () {
        // Arrange
        $world = buildingsWorld();
        readBuildingsAs(null, $world['organization']);

        // Act
        $response = test()->getJson('/api/v1/buildings');

        // Assert
        $response->assertForbidden();
    });

    it('is refused without an organization', function () {
        // Arrange
        test()->actingAs(User::factory()->create());
        useAppRole();

        // Act
        $response = test()->getJson('/api/v1/buildings');

        // Assert
        $response->assertForbidden();
    });
});

describe('one building', function () {
    it('is shown with its place and billing', function () {
        // Arrange
        $world = buildingsWorld();
        $publicId = listedBuildingPublicId($world['buildings']['A-1']);
        readBuildingsAs('building.manager', $world['organization'], $world['buildings']['A-1']);

        // Act
        $response = test()->getJson("/api/v1/buildings/{$publicId}");

        // Assert
        $response->assertOk()->assertJson(['data' => [
            'id' => $publicId, 'code' => 'A-1', 'name' => 'Asha Villa', 'status' => 'active', 'owned' => true, 'city' => 'Dhaka',
            'timezone' => 'Asia/Dhaka', 'currency' => 'BDT', 'billing_mode' => 'internal_cost_allocation',
        ]]);
    });

    it('is not found when the user may not read it', function (string $code, bool $rowLevelSecurity) {
        // Arrange
        $world = buildingsWorld();
        $publicId = listedBuildingPublicId($world['buildings'][$code]);
        readBuildingsAs('building.manager', $world['organization'], $world['buildings']['A-1'], $rowLevelSecurity);

        // Act
        $response = test()->getJson("/api/v1/buildings/{$publicId}");

        // Assert
        $response->assertNotFound();
    })->with([
        'another building of the organization' => ['B-1'],
        'a stranger\'s building' => ['X-1'],
    ])->with('building layers');
});
