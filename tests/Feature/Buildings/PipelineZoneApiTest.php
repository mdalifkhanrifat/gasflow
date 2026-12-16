<?php

/**
 * The pipeline zones of a building (D80-6F, V7.50): setup.view in the
 * building lists them; setup.manage adds, changes and deletes them where
 * flats are written and the building's plan has module.system_setup. Under
 * row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    // A license that names no feature, so the plan decides.
    TestLicense::install($this->app, ['features' => []]);
    $this->organizationId = TestRecords::organization(['organization_type' => 'building_owner']);
    $this->buildingId = TestRecords::building($this->organizationId);
    TestRecords::buildingSubscription([
        'building_id' => $this->buildingId,
        'plan_version_id' => TestRecords::activePlanVersion(features: ['module.billing', 'module.system_setup']),
    ]);
    $this->zoneId = TestRecords::pipelineZone($this->buildingId, ['code' => 'NORTH', 'name' => 'North riser']);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id').'/pipeline-zones';
});

dataset('zone layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnZonesAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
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

describe('the pipeline zones of a building', function () {
    it('are listed by code, with whether the user writes them', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::pipelineZone($this->buildingId, ['code' => 'EAST', 'name' => 'East riser']);
        workOnZonesAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.*.code', ['EAST', 'NORTH'])
            ->assertJsonPath('data.1.name', 'North riser')->assertJsonPath('meta.manages', true);
    })->with('zone layers');

    it('are read by the caretaker, who does not write them', function () {
        // Arrange
        workOnZonesAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->postJson($this->url, ['code' => 'WEST', 'name' => 'West riser']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    });

    it('are not shown without setup.view there', function () {
        // Arrange
        workOnZonesAs('organization.vendor_staff', $this->organizationId);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    });

    it('are not shown to another organization', function () {
        // Arrange
        workOnZonesAs('organization.admin', TestRecords::organization());

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    });

    it('are not written where the plan has no system setup', function () {
        // Arrange
        $otherId = TestRecords::building($this->organizationId);
        $url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $otherId)->value('public_id').'/pipeline-zones';
        workOnZonesAs('organization.admin', $this->organizationId);

        // Act
        $list = test()->getJson($url);
        $write = test()->postJson($url, ['code' => 'WEST', 'name' => 'West riser']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    });
});

describe('adding a pipeline zone', function () {
    it('is done by the organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        workOnZonesAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, ['code' => 'WEST', 'name' => 'West riser', 'description' => 'Floors 1–6']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.code', 'WEST')->assertJsonPath('data.status', 'active');
        expect(DB::table('pipeline_zones')->where('building_id', $this->buildingId)->where('code', 'WEST')->exists())->toBeTrue();
    })->with('zone layers');

    it('is done by the building manager in their building', function () {
        // Arrange
        workOnZonesAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->postJson($this->url, ['code' => 'WEST', 'name' => 'West riser']);

        // Assert
        $response->assertCreated();
    });

    it('refuses a code the building already has, deleted zones included', function (bool $deleted) {
        // Arrange
        if ($deleted) {
            DB::table('pipeline_zones')->where('id', $this->zoneId)->delete();
        }
        workOnZonesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['code' => 'NORTH', 'name' => 'Again']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('code');
    })->with(['live' => [false], 'deleted' => [true]]);

    it('refuses a code that is not upper case letters, digits and dashes', function () {
        // Arrange
        workOnZonesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['code' => 'north riser', 'name' => 'North']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('code');
    });
});

describe('changing a pipeline zone', function () {
    it('keeps its own code and takes a new name', function (bool $rowLevelSecurity) {
        // Arrange
        workOnZonesAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$this->zoneId}", ['code' => 'NORTH', 'name' => 'North main']);

        // Assert
        $response->assertOk()->assertJsonPath('data.name', 'North main');
    })->with('zone layers');

    it('does not reach a zone of another building', function () {
        // Arrange
        $otherZone = TestRecords::pipelineZone();
        workOnZonesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$otherZone}", ['code' => 'NORTH', 'name' => 'North main']);

        // Assert
        $response->assertNotFound();
    });
});

describe('deleting a pipeline zone', function () {
    it('hides it into the recycle bin', function (bool $rowLevelSecurity) {
        // Arrange
        workOnZonesAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->deleteJson("{$this->url}/{$this->zoneId}");

        // Assert
        $response->assertNoContent();
        expect((bool) DB::table('pipeline_zones')->where('id', $this->zoneId)->value('is_deleted'))->toBeTrue();
    })->with('zone layers');

    it('is refused while a setup task there is open', function () {
        // Arrange
        TestRecords::setupTask($this->buildingId, ['pipeline_zone_id' => $this->zoneId]);
        workOnZonesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson("{$this->url}/{$this->zoneId}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('zone');
    });
});
