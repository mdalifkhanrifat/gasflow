<?php

/**
 * The recycle bin through the API (D78): which tables hold hidden rows, the
 * rows of one table, and bringing one back with a reason. Organization admin
 * and super admin hold recycle_bin.view / .restore; row-level security keeps
 * a tenant to its own rows; the platform's tables are the platform's.
 */

use App\Http\Resources\Lifecycle\HiddenRecordResource;
use App\Models\User;
use App\Services\Lifecycle\RecycleBin\RecycleBin;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId);
    TestRecords::buildingSubscription([
        'building_id' => $this->buildingId, 'plan_version_id' => TestRecords::activePlanVersion(null, '2026-01-01', ['module.system_setup']),
    ]);
    $this->admin = recycleBinMember($this->organizationId);
});

function recycleBinMember(int $organizationId, string $role = 'organization.admin'): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => 'Amina Admin']);
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);

    return $user;
}

function recycleBinSuperAdmin(): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

    return $user;
}

/**
 * A pipeline zone of the building, hidden with a reason by the given user.
 */
function hiddenZone(int $buildingId, string $name = 'Riser zone', ?User $by = null): int
{
    $id = TestRecords::pipelineZone($buildingId, ['name' => $name]);
    setDatabaseContext(['user_id' => $by->id ?? '', 'lifecycle_reason' => 'Entered twice', 'ip_city' => 'Dhaka']);
    DB::table('pipeline_zones')->where('id', $id)->delete();
    setDatabaseContext(['user_id' => '', 'lifecycle_reason' => '', 'ip_city' => '']);

    return $id;
}

function openRecycleBinAs(User $user, ?int $organizationId): void
{
    test()->actingAs($user);
    if ($organizationId !== null) {
        test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    }
    useAppRole();
}

describe('the tables', function () {
    it('lists the tables that hold hidden rows, with their count', function () {
        // Arrange
        hiddenZone($this->buildingId, 'North riser');
        hiddenZone($this->buildingId, 'South riser');
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $tables = test()->getJson('/api/v1/recycle-bin')->assertOk()->json('data');

        // Assert
        expect($tables)->toContain(['entity' => 'pipeline_zones', 'module' => 'installations', 'hidden' => 2]);
    });

    it('leaves out the platform tables for an organization admin', function () {
        // Arrange
        $versionId = TestRecords::planVersion();
        DB::table('plan_versions')->where('id', $versionId)->delete();
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $entities = array_column(test()->getJson('/api/v1/recycle-bin')->assertOk()->json('data'), 'entity');

        // Assert
        expect($entities)->not->toContain('plan_versions');
    });

    it('shows the platform tables to the super admin', function () {
        // Arrange
        $versionId = TestRecords::planVersion();
        DB::table('plan_versions')->where('id', $versionId)->delete();
        openRecycleBinAs(recycleBinSuperAdmin(), null);

        // Act
        $entities = array_column(test()->getJson('/api/v1/recycle-bin')->assertOk()->json('data'), 'entity');

        // Assert
        expect($entities)->toContain('plan_versions');
    });

    it('refuses a member without recycle_bin.view', function () {
        // Arrange
        $staff = recycleBinMember($this->organizationId, 'organization.vendor_staff');
        openRecycleBinAs($staff, $this->organizationId);

        // Act
        $response = test()->getJson('/api/v1/recycle-bin');

        // Assert
        $response->assertForbidden();
    });
});

describe('the rows of a table', function () {
    it('shows each hidden row with its title, who hid it, when and why', function () {
        // Arrange
        $id = hiddenZone($this->buildingId, 'North riser', $this->admin);
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $row = test()->getJson('/api/v1/recycle-bin/pipeline_zones')->assertOk()->json('data.0');

        // Assert
        expect([$row['record_key'], $row['title'], $row['deleted_by'], $row['reason'], $row['ip_city']])
            ->toBe([(string) $id, 'North riser', 'Amina Admin', 'Entered twice', 'Dhaka']);
    });

    it('shows the device and place only with audit.view', function () {
        // Arrange
        hiddenZone($this->buildingId);
        $hidden = app(RecycleBin::class)->hidden('pipeline_zones')->items()[0];
        $withoutAudit = Request::create('/api/v1/recycle-bin/pipeline_zones');

        // Act
        $row = (new HiddenRecordResource($hidden))->toArray($withoutAudit);

        // Assert
        expect($row)->toHaveKey('reason')->not->toHaveKey('ip_city');
    });

    it('finds rows by their title', function () {
        // Arrange
        hiddenZone($this->buildingId, 'North riser');
        hiddenZone($this->buildingId, 'South riser');
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $titles = array_column(test()->getJson('/api/v1/recycle-bin/pipeline_zones?search=north')->assertOk()->json('data'), 'title');

        // Assert
        expect($titles)->toBe(['North riser']);
    });

    it('shows and finds a customer by name', function () {
        // Arrange
        $customerId = TestRecords::customer($this->organizationId, ['full_name' => 'Nasrin Akter', 'email' => 'nasrin@example.test']);
        DB::table('customers')->where('id', $customerId)->delete();
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $titles = array_column(test()->getJson('/api/v1/recycle-bin/customers?search=nasrin akter')->assertOk()->json('data'), 'title');

        // Assert
        expect($titles)->toBe(['Nasrin Akter']);
    });

    it('shows and finds a meter by its number', function () {
        // Arrange
        DB::table('meters')->where('id', TestRecords::meter($this->buildingId, ['meter_number' => 'KG-4711']))->delete();
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $titles = array_column(test()->getJson('/api/v1/recycle-bin/meters?search=kg-47')->assertOk()->json('data'), 'title');

        // Assert
        expect($titles)->toBe(['KG-4711']);
    });

    it('does not show another organization\'s hidden rows', function () {
        // Arrange
        $otherBuilding = TestRecords::building(TestRecords::organization());
        hiddenZone($otherBuilding, 'Their riser');
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $rows = test()->getJson('/api/v1/recycle-bin/pipeline_zones')->assertOk()->json('data');

        // Assert
        expect($rows)->toBe([]);
    });

    it('answers 404 for a platform table or a table outside the bin', function (string $entity) {
        // Arrange
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $response = test()->getJson("/api/v1/recycle-bin/{$entity}");

        // Assert
        $response->assertNotFound();
    })->with(['platform table' => ['plan_versions'], 'outside the bin' => ['invoices'], 'unknown' => ['no_such_table']]);
});

describe('restoring', function () {
    it('brings a hidden row back with the reason in the trail', function () {
        // Arrange
        $id = hiddenZone($this->buildingId);
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/pipeline_zones/{$id}/restore", ['reason' => 'Still in use']);

        // Assert
        $response->assertNoContent();
        expect(DB::table('pipeline_zones')->where('id', $id)->value('is_deleted'))->toBeFalse()
            ->and(DB::table('status_change_logs')->where('entity_name', 'pipeline_zones')->where('record_key', (string) $id)->latest('id')->value('reason'))
            ->toBe('Still in use');
    });

    it('needs a reason', function () {
        // Arrange
        $id = hiddenZone($this->buildingId);
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/pipeline_zones/{$id}/restore", ['reason' => '']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    });

    it('answers 404 for another organization\'s row and changes nothing', function () {
        // Arrange
        $id = hiddenZone(TestRecords::building(TestRecords::organization()));
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/pipeline_zones/{$id}/restore", ['reason' => 'Mine now']);

        // Assert
        $response->assertNotFound();
        DB::statement('RESET ROLE');
        expect(DB::table('pipeline_zones')->where('id', $id)->value('is_deleted'))->toBeTrue();
    });

    it('refuses platform staff switched into an organization (read only)', function () {
        // Arrange
        $id = hiddenZone($this->buildingId);
        test()->actingAs(recycleBinSuperAdmin())->withSession([TenantChoice::SESSION_KEY => [
            'organization_id' => $this->organizationId, 'building_id' => null,
            'switched_into' => (string) DB::table('organizations')->where('id', $this->organizationId)->value('public_id'),
        ]]);
        useAppRole();

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/pipeline_zones/{$id}/restore", ['reason' => 'Still in use']);

        // Assert
        $response->assertForbidden();
    });

    it('answers 422 when another row now holds its place', function () {
        // Arrange
        $planId = (int) DB::table('plan_versions')->where('id', TestRecords::planVersion())->value('saas_plan_id');
        $hiddenId = (int) DB::table('plan_versions')->where('saas_plan_id', $planId)->value('id');
        DB::table('plan_versions')->where('id', $hiddenId)->delete();
        TestRecords::planVersion($planId);
        openRecycleBinAs(recycleBinSuperAdmin(), null);

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/plan_versions/{$hiddenId}/restore", ['reason' => 'Discarded by mistake']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('lifecycle');
    });

    it('answers 422 with a readable reason when the record it belongs to is deleted', function () {
        // Arrange
        $flatId = TestRecords::flat($this->buildingId);
        DB::table('flats')->where('id', $flatId)->delete();
        DB::table('buildings')->where('id', $this->buildingId)->delete();
        openRecycleBinAs($this->admin, $this->organizationId);

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/flats/{$flatId}/restore", ['reason' => 'Deleted by mistake']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['lifecycle' => __('lifecycle.restore_parent_hidden')]);
    });

    it('lets the super admin bring back a plan version', function () {
        // Arrange
        $versionId = TestRecords::planVersion();
        DB::table('plan_versions')->where('id', $versionId)->delete();
        openRecycleBinAs(recycleBinSuperAdmin(), null);

        // Act
        $response = test()->postJson("/api/v1/recycle-bin/plan_versions/{$versionId}/restore", ['reason' => 'Discarded by mistake']);

        // Assert
        $response->assertNoContent();
        expect(DB::table('plan_versions')->where('id', $versionId)->value('is_deleted'))->toBeFalse();
    });
});
