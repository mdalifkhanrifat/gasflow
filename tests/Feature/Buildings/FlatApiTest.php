<?php

/**
 * The flats of a building (D80-6C, D81): a holder of flat.view in the
 * building lists them; flat.manage adds, changes and deletes them, in a
 * building the organization owns or manages under a building_manager grant.
 * Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId);
    $this->flatId = TestRecords::flat($this->buildingId, ['code' => 'A-1', 'floor_label' => '1st', 'area_sqft' => 950]);
    $this->url = flatsUrl($this->buildingId);
});

dataset('flat layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

function flatsUrl(int $buildingId): string
{
    return '/api/v1/buildings/'.DB::table('buildings')->where('id', $buildingId)->value('public_id').'/flats';
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnFlatsAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
{
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    $buildingId === null
        ? TestRecords::membershipRole($membershipId, $role)
        : TestRecords::buildingRole($membershipId, $buildingId, $role);
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

describe('the flats of a building', function () {
    it('are listed by code, without the deleted ones and other buildings\' ones', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::flat($this->buildingId, ['code' => 'A-0']);
        DB::table('flats')->where('id', TestRecords::flat($this->buildingId))->delete();
        TestRecords::flat(TestRecords::building($this->organizationId));
        workOnFlatsAs('organization.vendor_staff', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.*.code', ['A-0', 'A-1'])
            ->assertJsonPath('data.1.floor_label', '1st')->assertJsonPath('data.1.area_sqft', '950.00');
    })->with('flat layers');

    it('are shown to a caretaker of the building only', function (bool $rowLevelSecurity) {
        // Arrange
        $otherUrl = flatsUrl(TestRecords::building($this->organizationId));
        workOnFlatsAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $answers = [test()->getJson($this->url)->status(), test()->getJson($otherUrl)->status()];

        // Assert
        expect($answers)->toBe([200, 404]);
    })->with('flat layers');

    it('are not found by another organization', function (bool $rowLevelSecurity) {
        // Arrange
        workOnFlatsAs('organization.admin', TestRecords::organization(), rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    })->with('flat layers');
});

describe('a flat', function () {
    it('is added by the manager of the building', function () {
        // Arrange
        workOnFlatsAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->postJson($this->url, ['code' => 'B-2', 'floor_label' => '2nd', 'area_sqft' => 1200.5]);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['code' => 'B-2', 'floor_label' => '2nd', 'area_sqft' => '1200.50', 'status' => 'active']]);
    });

    it('needs its details', function (array $details, string $field) {
        // Arrange
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['code' => 'B-2', ...$details]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a code of the building not taken yet' => [['code' => 'A-1'], 'code'],
        'a code in capitals' => [['code' => 'b 2'], 'code'],
        'a real area' => [['area_sqft' => -5], 'area_sqft'],
    ]);

    it('may have a code another building uses', function () {
        // Arrange
        TestRecords::flat(TestRecords::building($this->organizationId), ['code' => 'B-2']);
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['code' => 'B-2']);

        // Assert
        $response->assertCreated();
    });

    it('is changed, keeping its code', function () {
        // Arrange
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->flatId}", ['code' => 'A-1', 'floor_label' => null, 'area_sqft' => 1000]);

        // Assert
        $response->assertOk()->assertJson(['data' => ['code' => 'A-1', 'floor_label' => null, 'area_sqft' => '1000.00']]);
    });

    it('moves to another status', function (string $status) {
        // Arrange
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->flatId}/status", ['status' => $status]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', $status);
    })->with(['inactive', 'under_maintenance']);

    it('is deleted into the recycle bin', function () {
        // Arrange
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        test()->deleteJson("{$this->url}/{$this->flatId}")->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('flats')->where('id', $this->flatId)->value('is_deleted'))->toBeTrue();
    });

    it('is not deleted while someone lives there', function () {
        // Arrange
        TestRecords::occupancy($this->flatId, '2026-01-01');
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson("{$this->url}/{$this->flatId}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['flat' => __('buildings.flat_is_occupied')]);
    });

    it('is deleted once its occupancy was cancelled', function () {
        // Arrange
        $occupancyId = TestRecords::occupancy($this->flatId, '2026-01-01');
        DB::table('flat_occupancies')->where('id', $occupancyId)->update(['status' => 'cancelled']);
        workOnFlatsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson("{$this->url}/{$this->flatId}");

        // Assert
        $response->assertNoContent();
    });
});

describe('under a grant', function () {
    it('a building manager\'s organization writes the flats, any other only reads', function (string $accessRole, int $status, bool $manages) {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => $accessRole]);
        workOnFlatsAs('organization.admin', $granteeId);

        // Act
        $building = test()->getJson(dirname($this->url));
        $write = test()->postJson($this->url, ['code' => 'B-2']);

        // Assert
        $building->assertOk()->assertJsonPath('meta.manages_flats', $manages);
        $write->assertStatus($status);
    })->with(['building manager' => ['building_manager', 201, true], 'gas vendor' => ['gas_vendor', 404, false]]);
});

describe('a flat the user may not write', function () {
    it('is not found', function (string $method, string $path, array $data, bool $ownBuilding, bool $rowLevelSecurity) {
        // Arrange: a reader of the building, or an admin who names a flat of another building in their own.
        $url = $this->url;
        if ($ownBuilding) {
            $organizationId = TestRecords::organization();
            $url = flatsUrl(TestRecords::building($organizationId));
            workOnFlatsAs('organization.admin', $organizationId, rowLevelSecurity: $rowLevelSecurity);
        } else {
            workOnFlatsAs('organization.vendor_staff', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);
        }

        // Act
        $response = test()->json($method, "{$url}/{$this->flatId}{$path}", $data);

        // Assert
        $response->assertNotFound();
    })->with([
        'change' => ['PUT', '', ['code' => 'A-9']],
        'status' => ['PUT', '/status', ['status' => 'inactive']],
        'delete' => ['DELETE', '', []],
    ])->with(['as a reader' => [false], 'through another building' => [true]])->with('flat layers');
});
