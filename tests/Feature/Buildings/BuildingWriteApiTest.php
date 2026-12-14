<?php

/**
 * Writing buildings (D80-6B, D81): the owner's holder of building.create and
 * building.update adds, changes, opens, suspends, archives and deletes the
 * organization's own buildings; a grantee only reads them. Under row-level
 * security.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['code' => 'LAKE-1', 'name' => 'Lake View']);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id');
});

function writeBuildingsAs(string $role, int $organizationId): void
{
    $user = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    useAppRole();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function buildingDetails(array $overrides = []): array
{
    return [...[
        'code' => 'HILL-2', 'name' => 'Hill Side', 'address' => '12 Hill Road', 'city' => 'Chattogram', 'district' => 'Chattogram',
        'billing_mode' => 'authorized_meter_billing', 'utility_account_reference' => 'KGDCL-991',
    ], ...$overrides];
}

describe('a new building', function () {
    it('belongs to the organization of its admin', function () {
        // Arrange
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/buildings', buildingDetails());

        // Assert
        $response->assertCreated()->assertJson(['data' => [...buildingDetails(), 'owned' => true, 'status' => 'active', 'currency' => 'BDT']]);
    });

    it('needs its details', function (array $overrides, string $field) {
        // Arrange
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/buildings', buildingDetails($overrides));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a name' => [['name' => ''], 'name'],
        'a code of the organization not taken yet' => [['code' => 'LAKE-1'], 'code'],
        'a code in capitals' => [['code' => 'hill 2'], 'code'],
        'a known billing mode' => [['billing_mode' => 'free'], 'billing_mode'],
    ]);

    it('may have a code another organization uses', function () {
        // Arrange
        TestRecords::building(null, ['code' => 'HILL-2']);
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/buildings', buildingDetails());

        // Assert
        $response->assertCreated();
    });

    it('is refused to gas vendor staff', function () {
        // Arrange
        writeBuildingsAs('organization.vendor_staff', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/buildings', buildingDetails());

        // Assert
        $response->assertForbidden();
    });
});

describe('a building of the organization', function () {
    it('is changed by its admin, keeping its code', function () {
        // Arrange
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->url, buildingDetails(['code' => 'LAKE-1', 'city' => null]));

        // Assert
        $response->assertOk()->assertJson(['data' => ['code' => 'LAKE-1', 'name' => 'Hill Side', 'city' => null]]);
    });

    it('moves to another status', function (string $status) {
        // Arrange
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->url.'/status', ['status' => $status]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', $status);
    })->with(['suspended', 'archived']);

    it('does not go back to draft', function () {
        // Arrange
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->url.'/status', ['status' => 'draft']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('status');
    });

    it('is deleted into the recycle bin', function () {
        // Arrange
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        test()->deleteJson($this->url)->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('buildings')->where('id', $this->buildingId)->value('is_deleted'))->toBeTrue();
    });

    it('is not deleted with live flats', function () {
        // Arrange
        TestRecords::flat($this->buildingId);
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson($this->url);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['building' => __('buildings.has_flats')]);
    });

    it('is not deleted while another organization has access', function () {
        // Arrange
        TestRecords::accessGrant($this->buildingId, TestRecords::organization());
        writeBuildingsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson($this->url);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['building' => __('buildings.has_grants')]);
    });
});

describe('a building the user only reads', function () {
    it('is not found to a write', function (string $method, string $path, array $data, bool $grantee) {
        // Arrange
        $organizationId = $this->organizationId;
        if ($grantee) {
            $organizationId = TestRecords::organization();
            TestRecords::accessGrant($this->buildingId, $organizationId, ['access_role' => 'building_manager']);
        }
        writeBuildingsAs($grantee ? 'organization.admin' : 'organization.vendor_staff', $organizationId);

        // Act
        $response = test()->json($method, $this->url.$path, $data);

        // Assert
        $response->assertNotFound();
    })->with([
        'change' => ['PUT', '', ['code' => 'HILL-2', 'name' => 'Mine', 'billing_mode' => 'internal_cost_allocation']],
        'status' => ['PUT', '/status', ['status' => 'archived']],
        'delete' => ['DELETE', '', []],
    ])->with(['as gas vendor staff' => [false], 'as a grantee\'s admin' => [true]]);
});
