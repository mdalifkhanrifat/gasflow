<?php

/**
 * The buildings the platform's subscription work names (owner decision D77,
 * design V7.41): platform_subscription_buildings(), asked by the runtime
 * role without an organization context, as the app does.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * The runtime role as a new platform user with the given platform role,
 * without an organization context: the super admin holds both subscription
 * permissions, the test role none.
 */
function subscriptionBuildingsAsPlatform(string $role = 'platform.super_admin'): void
{
    $userId = TestRecords::user();
    DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId($role)]);
    setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
    useAppRole();
}

/**
 * @return array<string, object>
 */
function subscriptionBuildings(): array
{
    return collect(DB::select('select * from platform_subscription_buildings()'))->keyBy('public_id')->all();
}

function subscriptionBuildingPublicId(string $table, int $id): string
{
    return (string) DB::table($table)->where('id', $id)->value('public_id');
}

describe('the subscription buildings lookup', function () {
    it('names any building and its owner to the platform', function () {
        // Arrange
        $organizationId = TestRecords::organization(['code' => 'PADMA-GAS', 'name' => 'Padma Gas']);
        $buildingId = TestRecords::building($organizationId, ['code' => 'LAKE-1', 'name' => 'Lake View', 'city' => 'Dhaka', 'timezone' => 'Asia/Dhaka']);
        $publicId = subscriptionBuildingPublicId('buildings', $buildingId);
        $organizationPublicId = subscriptionBuildingPublicId('organizations', $organizationId);
        subscriptionBuildingsAsPlatform();

        // Act
        $row = subscriptionBuildings()[$publicId] ?? null;

        // Assert
        expect($row)->not->toBeNull()
            ->and([$row->building_id, $row->code, $row->name, $row->city, $row->timezone, $row->status, $row->is_deleted])
            ->toBe([$buildingId, 'LAKE-1', 'Lake View', 'Dhaka', 'Asia/Dhaka', 'active', false])
            ->and([$row->organization_public_id, $row->organization_code, $row->organization_name, $row->organization_status])
            ->toBe([$organizationPublicId, 'PADMA-GAS', 'Padma Gas', 'active']);
    });

    it('keeps a deleted building, flagged, for its subscription history', function () {
        // Arrange
        $buildingId = TestRecords::building();
        DB::table('buildings')->where('id', $buildingId)->delete();
        $publicId = subscriptionBuildingPublicId('buildings', $buildingId);
        subscriptionBuildingsAsPlatform();

        // Act
        $row = subscriptionBuildings()[$publicId];

        // Assert
        expect($row->is_deleted)->toBeTrue();
    });

    it('shows nothing to a platform user without a subscription permission', function () {
        // Arrange
        TestRecords::building();
        subscriptionBuildingsAsPlatform('platform.test_role');

        // Act
        $rows = subscriptionBuildings();

        // Assert
        expect($rows)->toBe([]);
    });

    it('shows nothing to an organization admin, even of its own buildings', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::building($organizationId);
        $userId = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $userId), 'organization.admin');
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
        useAppRole();

        // Act
        $rows = subscriptionBuildings();

        // Assert
        expect($rows)->toBe([]);
    });

    it('shows nothing without a context user', function () {
        // Arrange
        TestRecords::building();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();

        // Act
        $rows = subscriptionBuildings();

        // Assert
        expect($rows)->toBe([]);
    });
});
