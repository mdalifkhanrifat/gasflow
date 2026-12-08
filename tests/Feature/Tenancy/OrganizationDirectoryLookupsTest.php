<?php

/**
 * The platform's organization directory (owner decision D73-4, design
 * V7.39): platform_organization_directory() and
 * platform_organization_buildings(), asked by the runtime role without an
 * organization context, as the app does.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * The runtime role as a new super admin without an organization context.
 */
function directoryAsPlatform(): void
{
    $userId = TestRecords::user();
    DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId('platform.super_admin')]);
    setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
    useAppRole();
}

/**
 * The runtime role as an organization admin working in its organization.
 */
function directoryAsOrganizationAdmin(int $organizationId): void
{
    $userId = TestRecords::user();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $userId), 'organization.admin');
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
    useAppRole();
}

/**
 * @return array<string, object>
 */
function directoryRows(): array
{
    return collect(DB::select('select * from platform_organization_directory()'))->keyBy('public_id')->all();
}

/**
 * @return array<string, object>
 */
function directoryBuildingsOf(string $organizationPublicId): array
{
    return collect(DB::select('select * from platform_organization_buildings(?)', [$organizationPublicId]))->keyBy('public_id')->all();
}

function directoryPublicId(string $table, int $id): string
{
    return (string) DB::table($table)->where('id', $id)->value('public_id');
}

describe('the organization directory', function () {
    it('lists organizations the platform neither created nor belongs to', function () {
        // Arrange
        $organizationId = TestRecords::organization(['code' => 'PADMA-GAS', 'name' => 'Padma Gas', 'organization_type' => 'building_owner']);
        $publicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryRows()[$publicId] ?? null;

        // Assert
        expect($row)->not->toBeNull()
            ->and([$row->code, $row->name, $row->organization_type, $row->status])
            ->toBe(['PADMA-GAS', 'Padma Gas', 'building_owner', 'pending'])
            ->and($row->created_at)->not->toBeNull();
    });

    it('counts only the working members', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        foreach (['active', 'active', 'invited', 'suspended', 'revoked'] as $status) {
            TestRecords::membership($organizationId, TestRecords::user(), $status);
        }
        TestRecords::membership(TestRecords::organization(), TestRecords::user());
        $publicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryRows()[$publicId];

        // Assert
        expect($row->member_count)->toBe(2);
    });

    it('does not count a switched-off membership', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::membership($organizationId, TestRecords::user());
        $switchedOff = TestRecords::membership($organizationId, TestRecords::user());
        DB::table('organization_memberships')->where('id', $switchedOff)->update(['is_active' => false]);
        $publicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryRows()[$publicId];

        // Assert
        expect($row->member_count)->toBe(1);
    });

    it('counts the buildings it owns, not those it is granted or that are deleted', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        TestRecords::building($organizationId);
        DB::table('buildings')->where('id', TestRecords::building($organizationId))->delete();
        TestRecords::accessGrant(TestRecords::building(), $organizationId);
        $publicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryRows()[$publicId];

        // Assert
        expect($row->building_count)->toBe(2);
    });

    it('leaves out a deleted organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $publicId = directoryPublicId('organizations', $organizationId);
        DB::table('organizations')->where('id', $organizationId)->delete();
        directoryAsPlatform();

        // Act
        $rows = directoryRows();

        // Assert
        expect($rows)->not->toHaveKey($publicId);
    });

    it('shows nothing to an organization admin', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::organization();
        directoryAsOrganizationAdmin($organizationId);

        // Act
        $rows = directoryRows();

        // Assert
        expect($rows)->toBe([]);
    });

    it('shows nothing without a context user', function () {
        // Arrange
        TestRecords::organization();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();

        // Act
        $rows = directoryRows();

        // Assert
        expect($rows)->toBe([]);
    });
});

describe('the buildings of an organization', function () {
    it('lists its buildings with their running subscription and plan', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $subscribed = TestRecords::building($organizationId, ['code' => 'LAKE-1', 'name' => 'Lake View', 'city' => 'Dhaka']);
        $versionId = TestRecords::activePlanVersion();
        TestRecords::buildingSubscription(['building_id' => $subscribed, 'plan_version_id' => $versionId, 'status' => 'active']);
        $version = DB::table('plan_versions')->join('saas_plans', 'saas_plans.id', '=', 'plan_versions.saas_plan_id')
            ->where('plan_versions.id', $versionId)->first(['saas_plans.code', 'saas_plans.name', 'plan_versions.version_no', 'plan_versions.billing_interval']);
        $publicId = directoryPublicId('buildings', $subscribed);
        $organizationPublicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryBuildingsOf($organizationPublicId)[$publicId];

        // Assert
        expect([$row->code, $row->name, $row->city, $row->status, $row->subscription_status, $row->plan_code, $row->plan_name, $row->plan_version_no, $row->billing_interval])
            ->toBe(['LAKE-1', 'Lake View', 'Dhaka', 'active', 'active', $version->code, $version->name, $version->version_no, $version->billing_interval])
            ->and($row->subscription_starts_at)->not->toBeNull();
    });

    it('shows a building without a subscription', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $publicId = directoryPublicId('buildings', TestRecords::building($organizationId));
        $organizationPublicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryBuildingsOf($organizationPublicId)[$publicId];

        // Assert
        expect([$row->subscription_status, $row->plan_code, $row->subscription_starts_at])->toBe([null, null, null]);
    });

    it('leaves out an ended subscription', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $buildingId = TestRecords::building($organizationId);
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => 'cancelled']);
        $publicId = directoryPublicId('buildings', $buildingId);
        $organizationPublicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $row = directoryBuildingsOf($organizationPublicId)[$publicId];

        // Assert
        expect($row->subscription_status)->toBeNull();
    });

    it('lists only the buildings it owns and has not deleted', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $kept = directoryPublicId('buildings', TestRecords::building($organizationId));
        DB::table('buildings')->where('id', TestRecords::building($organizationId))->delete();
        TestRecords::accessGrant(TestRecords::building(), $organizationId);
        $organizationPublicId = directoryPublicId('organizations', $organizationId);
        directoryAsPlatform();

        // Act
        $rows = directoryBuildingsOf($organizationPublicId);

        // Assert
        expect(array_keys($rows))->toBe([$kept]);
    });

    it('shows nothing of a deleted organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        $organizationPublicId = directoryPublicId('organizations', $organizationId);
        DB::table('organizations')->where('id', $organizationId)->delete();
        directoryAsPlatform();

        // Act
        $rows = directoryBuildingsOf($organizationPublicId);

        // Assert
        expect($rows)->toBe([]);
    });

    it('shows nothing to an organization admin, even of its own organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        $organizationPublicId = directoryPublicId('organizations', $organizationId);
        directoryAsOrganizationAdmin($organizationId);

        // Act
        $rows = directoryBuildingsOf($organizationPublicId);

        // Assert
        expect($rows)->toBe([]);
    });
});
