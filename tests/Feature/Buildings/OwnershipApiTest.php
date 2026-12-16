<?php

/**
 * The owners of a building over time (D80-6D, V7.48): ownership.view in the
 * building lists them; ownership.manage adds, corrects and ends them, in a
 * building the organization owns (a grantee only reads). Under row-level
 * security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization(['organization_type' => 'building_owner']);
    $this->buildingId = TestRecords::building($this->organizationId);
    $this->ownershipId = (int) DB::table('building_ownerships')->insertGetId([
        'building_id' => $this->buildingId, 'owner_name' => 'Karim', 'ownership_share' => 60, 'valid_from' => '2025-01-01',
    ]);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id').'/ownerships';
});

dataset('ownership layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnOwnersAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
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

describe('the owners of a building', function () {
    it('are listed newest first, with whether the user writes them', function (bool $rowLevelSecurity) {
        // Arrange
        DB::table('building_ownerships')->insert(['building_id' => $this->buildingId, 'owner_name' => 'Rahim', 'valid_from' => '2026-01-01']);
        workOnOwnersAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.*.owner_name', ['Rahim', 'Karim'])
            ->assertJsonPath('data.1.ownership_share', '60.0000')->assertJsonPath('meta.manages', true);
    })->with('ownership layers');

    it('are read by the building manager, who does not write them', function () {
        // Arrange
        workOnOwnersAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->postJson($this->url, ['owner_name' => 'Rahim', 'valid_from' => '2026-01-01']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    });

    it('are not shown to a caretaker', function () {
        // Arrange
        workOnOwnersAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    });

    it('are not found by another organization', function (bool $rowLevelSecurity) {
        // Arrange
        workOnOwnersAs('organization.admin', TestRecords::organization(), rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    })->with('ownership layers');
});

describe('an owner', function () {
    it('is added with a share and dates', function (bool $rowLevelSecurity) {
        // Arrange
        workOnOwnersAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, ['owner_name' => 'Rahim', 'contact_phone' => '01711000000', 'ownership_share' => 40, 'valid_from' => '2026-01-01']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.owner_name', 'Rahim')
            ->assertJsonPath('data.ownership_share', '40.0000')->assertJsonPath('data.valid_to', null);
    })->with('ownership layers');

    it('is refused when the shares pass 100% on a day', function () {
        // Arrange
        workOnOwnersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['owner_name' => 'Rahim', 'ownership_share' => 50, 'valid_from' => '2026-01-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['ownership_share' => '110%']);
    });

    it('needs its details', function (array $details, string $field) {
        // Arrange
        workOnOwnersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, [...['owner_name' => 'Rahim', 'valid_from' => '2026-01-01'], ...$details]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a name' => [['owner_name' => ''], 'owner_name'],
        'a first day' => [['valid_from' => null], 'valid_from'],
        'a last day after it' => [['valid_to' => '2025-12-31'], 'valid_to'],
        'a share up to 100' => [['ownership_share' => 101], 'ownership_share'],
    ]);

    it('gets its name and phone corrected, not its share', function () {
        // Arrange
        workOnOwnersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->ownershipId}", ['owner_name' => 'Karim Uddin', 'contact_phone' => '01811000000', 'ownership_share' => 10]);

        // Assert
        $response->assertOk()->assertJsonPath('data.owner_name', 'Karim Uddin')
            ->assertJsonPath('data.contact_phone', '01811000000')->assertJsonPath('data.ownership_share', '60.0000');
    });

    it('is ended once, on or after its first day', function () {
        // Arrange
        workOnOwnersAs('organization.admin', $this->organizationId);

        // Act
        $early = test()->putJson("{$this->url}/{$this->ownershipId}/end", ['valid_to' => '2024-12-31']);
        $ended = test()->putJson("{$this->url}/{$this->ownershipId}/end", ['valid_to' => '2025-12-31']);
        $again = test()->putJson("{$this->url}/{$this->ownershipId}/end", ['valid_to' => '2026-01-31']);

        // Assert
        $early->assertUnprocessable()->assertJsonValidationErrors('valid_to');
        $ended->assertOk()->assertJsonPath('data.valid_to', '2025-12-31');
        $again->assertUnprocessable()->assertJsonValidationErrors(['valid_to' => __('buildings.ownership_ended')]);
    });
});

describe('under a grant', function () {
    it('the grantee reads the owners but never writes them', function (string $accessRole) {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => $accessRole]);
        workOnOwnersAs('organization.admin', $granteeId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->putJson("{$this->url}/{$this->ownershipId}/end", ['valid_to' => '2025-12-31']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    })->with(['building_manager', 'gas_vendor']);
});

describe('an owner of another building', function () {
    it('is not found', function (string $path, array $data, bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization(['organization_type' => 'building_owner']);
        $url = '/api/v1/buildings/'.DB::table('buildings')->where('id', TestRecords::building($organizationId))->value('public_id').'/ownerships';
        workOnOwnersAs('organization.admin', $organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$url}/{$this->ownershipId}{$path}", $data);

        // Assert
        $response->assertNotFound();
    })->with([
        'correct' => ['', ['owner_name' => 'X']],
        'end' => ['/end', ['valid_to' => '2025-12-31']],
    ])->with('ownership layers');
});
