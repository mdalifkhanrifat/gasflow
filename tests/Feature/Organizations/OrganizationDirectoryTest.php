<?php

/**
 * The platform's organization directory API (owner decision D73-4, design
 * V7.39): every organization with its working members and owned buildings,
 * and one organization's buildings with their running subscription, for a
 * holder of platform.organization_directory only. Under row-level security
 * and by the application alone.
 */

use App\Models\Organizations\OrganizationDirectoryBuilding;
use App\Models\Organizations\OrganizationDirectoryEntry;
use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

dataset('organization directory layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

/**
 * A platform super admin (no membership anywhere), with the two-factor the role requires.
 */
function organizationDirectoryStaff(): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

    return $user;
}

/**
 * Signs the user in (without an organization context unless given) and,
 * under row-level security, ends the arrange as the runtime role.
 */
function browseOrganizationDirectoryAs(User $user, bool $rowLevelSecurity = true, ?int $organizationId = null): void
{
    test()->actingAs($user);
    if ($organizationId !== null) {
        test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    }
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

function organizationDirectoryPublicId(string $table, int $id): string
{
    return (string) DB::table($table)->where('id', $id)->value('public_id');
}

/**
 * @return list<string> the codes of the listed organizations, in order
 */
function listedDirectoryCodes(string $query = ''): array
{
    return array_column(test()->getJson('/api/v1/platform/organizations'.$query)->assertOk()->json('data'), 'code');
}

/**
 * @return list<string> the codes of the organization's listed buildings, in order
 */
function listedDirectoryBuildingCodes(string $organizationPublicId, string $query = ''): array
{
    return array_column(
        test()->getJson("/api/v1/platform/organizations/{$organizationPublicId}/buildings".$query)->assertOk()->json('data'),
        'code',
    );
}

describe('the directory', function () {
    it('lists organizations the platform neither created nor belongs to, with their figures', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization(['code' => 'PADMA', 'name' => 'Padma Gas', 'organization_type' => 'building_owner']);
        TestRecords::membership($organizationId, TestRecords::user());
        TestRecords::building($organizationId);
        TestRecords::building($organizationId);
        $publicId = organizationDirectoryPublicId('organizations', $organizationId);
        browseOrganizationDirectoryAs(organizationDirectoryStaff(), $rowLevelSecurity);

        // Act
        $rows = $this->getJson('/api/v1/platform/organizations')->assertOk()->json('data');

        // Assert
        expect($rows)->toHaveCount(1)
            ->and($rows[0])->toMatchArray([
                'id' => $publicId,
                'code' => 'PADMA', 'name' => 'Padma Gas', 'organization_type' => 'building_owner', 'status' => 'pending',
                'member_count' => 1, 'building_count' => 2,
            ])
            ->and($rows[0]['created_at'])->toBeString();
    })->with('organization directory layers');

    it('searches by name and code', function () {
        // Arrange
        TestRecords::organization(['code' => 'PADMA', 'name' => 'Padma Gas']);
        TestRecords::organization(['code' => 'JAMUNA', 'name' => 'Jamuna Energy']);
        TestRecords::organization(['code' => 'METRO-PADMA', 'name' => 'Metro Supply']);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $codes = listedDirectoryCodes('?search=padma');

        // Assert
        expect($codes)->toBe(['METRO-PADMA', 'PADMA']);
    });

    it('filters by type and status', function () {
        // Arrange
        TestRecords::organization(['code' => 'VENDOR', 'organization_type' => 'gas_vendor']);
        TestRecords::organization(['code' => 'OWNER', 'organization_type' => 'building_owner']);
        TestRecords::organization(['code' => 'SUSPENDED-OWNER', 'organization_type' => 'building_owner', 'status' => 'suspended']);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $codes = listedDirectoryCodes('?filter[organization_type]=building_owner&filter[status]=pending');

        // Assert
        expect($codes)->toBe(['OWNER']);
    });

    it('sorts by working members', function () {
        // Arrange
        $few = TestRecords::organization(['code' => 'FEW', 'name' => 'A']);
        $many = TestRecords::organization(['code' => 'MANY', 'name' => 'B']);
        TestRecords::organization(['code' => 'NONE', 'name' => 'C']);
        TestRecords::membership($few, TestRecords::user());
        TestRecords::membership($many, TestRecords::user());
        TestRecords::membership($many, TestRecords::user());
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $codes = listedDirectoryCodes('?sort=-member_count');

        // Assert
        expect($codes)->toBe(['MANY', 'FEW', 'NONE']);
    });

    it('sorts by owned buildings', function () {
        // Arrange
        $one = TestRecords::organization(['code' => 'ONE', 'name' => 'C']);
        $two = TestRecords::organization(['code' => 'TWO', 'name' => 'B']);
        TestRecords::organization(['code' => 'ZERO', 'name' => 'A']);
        TestRecords::building($one);
        TestRecords::building($two);
        TestRecords::building($two);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $codes = listedDirectoryCodes('?sort=building_count');

        // Assert
        expect($codes)->toBe(['ZERO', 'ONE', 'TWO']);
    });

    it('sums up the whole directory beside a filtered page', function () {
        // Arrange
        $vendor = TestRecords::organization(['organization_type' => 'gas_vendor']);
        $owner = TestRecords::organization(['organization_type' => 'building_owner', 'status' => 'suspended']);
        TestRecords::organization(['organization_type' => 'building_owner']);
        TestRecords::membership($vendor, TestRecords::user());
        TestRecords::membership($owner, TestRecords::user());
        TestRecords::building($owner);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $summary = $this->getJson('/api/v1/platform/organizations?filter[organization_type]=gas_vendor')->assertOk()->json('summary');

        // Assert
        expect($summary)->toBe([
            'organizations' => 3,
            'statuses' => ['pending' => 2, 'suspended' => 1],
            'members' => 2,
            'buildings' => 1,
        ]);
    });

    it('is still open to staff switched into an organization', function () {
        // Arrange
        $organizationId = TestRecords::organization(['code' => 'INSIDE']);
        TestRecords::organization(['code' => 'OUTSIDE']);
        $staff = organizationDirectoryStaff();
        $this->actingAs($staff)->withSession([TenantChoice::SESSION_KEY => [
            'organization_id' => $organizationId, 'building_id' => null,
            'switched_into' => organizationDirectoryPublicId('organizations', $organizationId),
        ]]);
        useAppRole();

        // Act
        $codes = listedDirectoryCodes();

        // Assert
        expect($codes)->toBe(['INSIDE', 'OUTSIDE']);
    });

    it('is refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $admin->id), 'organization.admin');
        browseOrganizationDirectoryAs($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->getJson('/api/v1/platform/organizations');

        // Assert
        $response->assertForbidden();
    })->with('organization directory layers');

    it('is refused to a guest', function () {
        // Arrange
        TestRecords::organization();

        // Act
        $response = $this->getJson('/api/v1/platform/organizations');

        // Assert
        $response->assertUnauthorized();
    });
});

describe('the buildings of an organization', function () {
    it('lists its buildings with their running subscription and plan', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        $buildingId = TestRecords::building($organizationId, ['code' => 'LAKE-1', 'name' => 'Lake View', 'city' => 'Dhaka']);
        $versionId = TestRecords::activePlanVersion();
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => $versionId, 'status' => 'active']);
        $plan = DB::table('plan_versions')->join('saas_plans', 'saas_plans.id', '=', 'plan_versions.saas_plan_id')
            ->where('plan_versions.id', $versionId)->first(['saas_plans.code', 'saas_plans.name', 'plan_versions.version_no', 'plan_versions.billing_interval']);
        $publicId = organizationDirectoryPublicId('buildings', $buildingId);
        $organizationPublicId = organizationDirectoryPublicId('organizations', $organizationId);
        browseOrganizationDirectoryAs(organizationDirectoryStaff(), $rowLevelSecurity);

        // Act
        $row = $this->getJson("/api/v1/platform/organizations/{$organizationPublicId}/buildings")->assertOk()->json('data.0');

        // Assert
        expect($row)->toMatchArray([
            'id' => $publicId,
            'code' => 'LAKE-1', 'name' => 'Lake View', 'city' => 'Dhaka', 'status' => 'active',
        ])->and($row['subscription'])->toMatchArray([
            'status' => 'active',
            'plan' => ['code' => $plan->code, 'name' => $plan->name, 'version_no' => $plan->version_no],
            'billing_interval' => $plan->billing_interval,
        ])->and($row['subscription']['starts_at'])->toBeString();
    })->with('organization directory layers');

    it('shows no subscription for a building without a running one', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        $organizationPublicId = organizationDirectoryPublicId('organizations', $organizationId);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $row = $this->getJson("/api/v1/platform/organizations/{$organizationPublicId}/buildings")->assertOk()->json('data.0');

        // Assert
        expect($row)->toHaveKey('subscription')->and($row['subscription'])->toBeNull();
    });

    it('lists only that organization\'s buildings', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId, ['code' => 'OWN']);
        TestRecords::building(TestRecords::organization(), ['code' => 'OTHER']);
        $organizationPublicId = organizationDirectoryPublicId('organizations', $organizationId);
        browseOrganizationDirectoryAs(organizationDirectoryStaff(), $rowLevelSecurity);

        // Act
        $codes = listedDirectoryBuildingCodes($organizationPublicId);

        // Assert
        expect($codes)->toBe(['OWN']);
    })->with('organization directory layers');

    it('searches by city and filters by the subscription\'s status', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $subscribed = TestRecords::building($organizationId, ['code' => 'DHK-RUNNING', 'city' => 'Dhaka']);
        TestRecords::buildingSubscription(['building_id' => $subscribed, 'status' => 'active']);
        TestRecords::building($organizationId, ['code' => 'DHK-NONE', 'city' => 'Dhaka']);
        $other = TestRecords::building($organizationId, ['code' => 'CTG-RUNNING', 'city' => 'Chattogram']);
        TestRecords::buildingSubscription(['building_id' => $other, 'status' => 'active']);
        $organizationPublicId = organizationDirectoryPublicId('organizations', $organizationId);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $codes = listedDirectoryBuildingCodes($organizationPublicId, '?search=dhaka&filter[subscription_status]=active');

        // Assert
        expect($codes)->toBe(['DHK-RUNNING']);
    });

    it('does not find an organization outside the directory', function (string $which) {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        $publicId = organizationDirectoryPublicId('organizations', $organizationId);
        DB::table('organizations')->where('id', $organizationId)->delete();
        $target = $which === 'deleted' ? $publicId : strtolower((string) Str::ulid());
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $response = $this->getJson("/api/v1/platform/organizations/{$target}/buildings");

        // Assert
        $response->assertNotFound();
    })->with(['deleted', 'unknown']);

    it('does not find an id that is no organization\'s', function () {
        // Arrange
        TestRecords::organization();
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $response = $this->getJson('/api/v1/platform/organizations/1/buildings');

        // Assert
        $response->assertNotFound();
    });

    it('finds an organization whose public id is not a ULID', function () {
        // Arrange
        $organizationId = TestRecords::organization(['public_id' => '01kcdp0000000000000000org2']);
        TestRecords::building($organizationId, ['code' => 'OLD-ID']);
        browseOrganizationDirectoryAs(organizationDirectoryStaff());

        // Act
        $codes = listedDirectoryBuildingCodes('01kcdp0000000000000000org2');

        // Assert
        expect($codes)->toBe(['OLD-ID']);
    });

    it('is refused to an organization admin, even for its own organization', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $admin->id), 'organization.admin');
        $organizationPublicId = organizationDirectoryPublicId('organizations', $organizationId);
        browseOrganizationDirectoryAs($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->getJson("/api/v1/platform/organizations/{$organizationPublicId}/buildings");

        // Assert
        $response->assertForbidden();
    })->with('organization directory layers');
});

describe('the directory models', function () {
    it('refuse to be saved', function (string $model) {
        // Arrange
        $entry = new $model;

        // Act & Assert
        expect(fn () => $entry->save())->toThrow(LogicException::class, 'is read-only');
    })->with([OrganizationDirectoryEntry::class, OrganizationDirectoryBuilding::class]);

    it('refuse to be deleted', function (string $model) {
        // Arrange
        $entry = (new $model)->newFromBuilder(['public_id' => 'x']);

        // Act & Assert
        expect(fn () => $entry->delete())->toThrow(LogicException::class, 'is read-only');
    })->with([OrganizationDirectoryEntry::class, OrganizationDirectoryBuilding::class]);
});
