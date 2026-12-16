<?php

/**
 * The setup tasks of a building (D80-6F, V7.50): setup.view in the building
 * lists them with the area catalogue; setup.manage adds, changes and moves
 * them where flats are written and the building's plan has
 * module.system_setup, assigning the writer's organization's people.
 * Completing stamps the time and the current user. Under row-level security
 * and by the application alone.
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
    $this->zoneId = TestRecords::pipelineZone($this->buildingId, ['code' => 'NORTH']);
    $this->taskId = TestRecords::setupTask($this->buildingId, ['title' => 'Lay the riser', 'due_date' => '2026-12-20']);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id');
});

dataset('task layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building, and gives them back.
 */
function workOnSetupTasksAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): User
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

    return $user;
}

describe('the setup tasks of a building', function () {
    it('are listed by due day, with the areas and whether the user writes them', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::setupTask($this->buildingId, ['title' => 'Inspect', 'setup_area_code' => 'safety_inspection']);
        TestRecords::setupTask($this->buildingId, ['title' => 'Survey', 'due_date' => '2026-12-18']);
        workOnSetupTasksAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->url}/setup-tasks");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.title', ['Survey', 'Lay the riser', 'Inspect'])
            ->assertJsonPath('data.2.area.code', 'safety_inspection')
            ->assertJsonPath('meta.manages', true)
            ->assertJsonPath('meta.areas.0.code', 'meter_topology')
            ->assertJsonPath('meta.areas.0.name.bn', fn (string $name) => $name !== 'Meter topology');
    })->with('task layers');

    it('are filtered by area and status', function () {
        // Arrange
        TestRecords::setupTask($this->buildingId, ['title' => 'Inspect', 'setup_area_code' => 'safety_inspection']);
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->url}/setup-tasks?filter[area]=safety_inspection&filter[status]=pending");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.title', ['Inspect']);
    });

    it('are read by the caretaker, who does not write them', function () {
        // Arrange
        workOnSetupTasksAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $list = test()->getJson("{$this->url}/setup-tasks");
        $write = test()->postJson("{$this->url}/setup-tasks", ['area' => 'pipeline', 'title' => 'Test the riser']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    });

    it('are not shown to another organization', function () {
        // Arrange
        workOnSetupTasksAs('organization.admin', TestRecords::organization());

        // Act
        $response = test()->getJson("{$this->url}/setup-tasks");

        // Assert
        $response->assertNotFound();
    });
});

describe('adding a setup task', function () {
    it('names its area, zone, assignee and due day', function (bool $rowLevelSecurity) {
        // Arrange
        $user = workOnSetupTasksAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->postJson("{$this->url}/setup-tasks", [
            'area' => 'riser_valves', 'pipeline_zone' => $this->zoneId, 'title' => 'Fit the valves',
            'assignee' => $user->public_id, 'due_date' => '2026-12-31', 'notes' => 'Floor 3 first',
        ]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.zone.code', 'NORTH')
            ->assertJsonPath('data.assignee.id', $user->public_id)->assertJsonPath('data.due_date', '2026-12-31');
    })->with('task layers');

    it('refuses an area outside the catalogue and a zone of another building', function () {
        // Arrange
        $otherZone = TestRecords::pipelineZone();
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/setup-tasks", ['area' => 'landscaping', 'pipeline_zone' => $otherZone, 'title' => 'X']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['area', 'pipeline_zone']);
    });

    it('refuses an assignee outside the organization', function () {
        // Arrange
        $stranger = User::factory()->create();
        TestRecords::membership(TestRecords::organization(), $stranger->id);
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/setup-tasks", ['area' => 'pipeline', 'title' => 'X', 'assignee' => $stranger->public_id]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('assignee');
    });
});

describe('changing a setup task', function () {
    it('changes an open task', function (bool $rowLevelSecurity) {
        // Arrange
        workOnSetupTasksAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/setup-tasks/{$this->taskId}", ['area' => 'pipeline', 'title' => 'Lay the main riser']);

        // Assert
        $response->assertOk()->assertJsonPath('data.title', 'Lay the main riser')->assertJsonPath('data.due_date', null);
    })->with('task layers');

    it('refuses a closed task', function () {
        // Arrange
        DB::table('building_setup_tasks')->where('id', $this->taskId)->update(['status' => 'cancelled']);
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/setup-tasks/{$this->taskId}", ['area' => 'pipeline', 'title' => 'Again']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('task');
    });

    it('does not reach a task of another building', function () {
        // Arrange
        $otherTask = TestRecords::setupTask();
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/setup-tasks/{$otherTask}", ['area' => 'pipeline', 'title' => 'Again']);

        // Assert
        $response->assertNotFound();
    });
});

describe('moving a setup task', function () {
    it('completes it with the time and the current user', function (bool $rowLevelSecurity) {
        // Arrange
        $user = workOnSetupTasksAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/setup-tasks/{$this->taskId}/status", ['status' => 'completed']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completed_by.id', $user->public_id)
            ->assertJsonPath('data.completed_at', fn (?string $at) => $at !== null);
    })->with('task layers');

    it('refuses a move its transitions do not allow', function (string $from, string $to) {
        // Arrange
        DB::table('building_setup_tasks')->where('id', $this->taskId)->update(['status' => $from]);
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/setup-tasks/{$this->taskId}/status", ['status' => $to]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('status');
    })->with([
        'blocked to completed' => ['blocked', 'completed'],
        'cancelled back to work' => ['cancelled', 'in_progress'],
    ]);
});

describe('the assignee picker', function () {
    it('finds the organization\'s active members by name', function () {
        // Arrange
        $nasrin = User::factory()->create(['name' => 'Nasrin Akter']);
        TestRecords::membership($this->organizationId, $nasrin->id);
        $outsider = User::factory()->create(['name' => 'Nasrin Other']);
        TestRecords::membership(TestRecords::organization(), $outsider->id);
        workOnSetupTasksAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->url}/setup-assignees?search=nasrin");

        // Assert
        $response->assertOk()->assertExactJson(['data' => [['id' => $nasrin->public_id, 'name' => 'Nasrin Akter']]]);
    });

    it('is not open to the caretaker', function () {
        // Arrange
        workOnSetupTasksAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->getJson("{$this->url}/setup-assignees");

        // Assert
        $response->assertNotFound();
    });
});
