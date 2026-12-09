<?php

/**
 * What a building may use follows its subscription (owner decision D73-3,
 * design V7.37): building_features() and building_has_feature().
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * A building of a new organization subscribed to a new offered version with
 * the given features.
 *
 * @param  list<string>  $features
 * @param  array<string, mixed>  $subscription
 * @return array{organization: int, building: int, version: int, subscription: int}
 */
function entitledBuilding(array $features = ['module.billing', 'module.gas_supply'], array $subscription = []): array
{
    $organizationId = TestRecords::organization();
    $buildingId = TestRecords::building($organizationId);
    $versionId = TestRecords::activePlanVersion(null, '2026-01-01', $features, ['trial_days' => 14]);
    $subscriptionId = TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => $versionId, 'status' => 'active', ...$subscription]);

    return ['organization' => $organizationId, 'building' => $buildingId, 'version' => $versionId, 'subscription' => $subscriptionId];
}

/**
 * The runtime role acting as a new member (no role) of the organization.
 */
function readFeaturesAs(int $organizationId): void
{
    $userId = TestRecords::user();
    TestRecords::membership($organizationId, $userId);
    useAppRole();
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
}

/**
 * @return array<string, int|null>
 */
function featuresOf(int $buildingId): array
{
    return collect(DB::select('select * from building_features(?) order by feature_code', [$buildingId]))
        ->mapWithKeys(fn (object $row) => [$row->feature_code => $row->limit_value])
        ->all();
}

describe('the features of a building', function () {
    it('are the enabled features of its running plan, with their limits', function () {
        // Arrange
        DB::table('feature_catalog')->insert([
            'feature_code' => 'reports.seats', 'module_code' => 'reporting', 'description' => 'Report seats', 'is_limitable' => true,
        ]);
        $world = entitledBuilding();
        $versionId = TestRecords::planVersion(null, '2026-01-01');
        DB::table('plan_features')->insert([
            ['plan_version_id' => $versionId, 'feature_code' => 'module.billing', 'enabled' => true, 'limit_value' => null],
            ['plan_version_id' => $versionId, 'feature_code' => 'reports.seats', 'enabled' => true, 'limit_value' => 12],
            ['plan_version_id' => $versionId, 'feature_code' => 'module.gas_supply', 'enabled' => false, 'limit_value' => null],
        ]);
        DB::table('plan_versions')->where('id', $versionId)->update(['status' => 'active']);
        moveSubscriptionTo($world['subscription'], 'cancelled');
        TestRecords::buildingSubscription(['building_id' => $world['building'], 'plan_version_id' => $versionId]);
        readFeaturesAs($world['organization']);

        // Act
        $features = featuresOf($world['building']);

        // Assert
        expect($features)->toBe(['module.billing' => null, 'reports.seats' => 12]);
    });

    it('keep working while payment is late', function (string $status) {
        // Arrange
        $world = entitledBuilding(subscription: ['status' => $status]);
        readFeaturesAs($world['organization']);

        // Act
        $features = array_keys(featuresOf($world['building']));

        // Assert
        expect($features)->toBe(['module.billing', 'module.gas_supply']);
    })->with(['trial', 'past_due', 'grace']);

    it('end with the subscription', function (string $status) {
        // Arrange
        $world = entitledBuilding(subscription: ['status' => $status]);
        readFeaturesAs($world['organization']);

        // Act
        $features = featuresOf($world['building']);

        // Assert
        expect($features)->toBe([]);
    })->with(['cancelled', 'expired']);

    it('count a subscription written earlier in the same transaction', function () {
        // Arrange: the transaction started before the subscription
        DB::select('select pg_sleep(0.05)');
        $startsAt = DB::selectOne('select clock_timestamp()::text as at')->at;
        $world = entitledBuilding(subscription: ['starts_at' => $startsAt]);
        readFeaturesAs($world['organization']);

        // Act
        $features = array_keys(featuresOf($world['building']));

        // Assert
        expect($features)->toBe(['module.billing', 'module.gas_supply']);
    });

    it('start with the subscription', function () {
        // Arrange
        $world = entitledBuilding(subscription: ['starts_at' => now()->addDay()]);
        readFeaturesAs($world['organization']);

        // Act
        $features = featuresOf($world['building']);

        // Assert
        expect($features)->toBe([]);
    });

    it('leave out a feature switched off in the catalogue', function () {
        // Arrange
        $world = entitledBuilding();
        DB::table('feature_catalog')->where('feature_code', 'module.gas_supply')->update(['is_active' => false]);
        readFeaturesAs($world['organization']);

        // Act
        $features = array_keys(featuresOf($world['building']));

        // Assert
        expect($features)->toBe(['module.billing']);
    });

    it('are told to a grantee of the building, who cannot read the subscription', function () {
        // Arrange
        $world = entitledBuilding();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($world['building'], $granteeId);
        readFeaturesAs($granteeId);

        // Act
        $features = array_keys(featuresOf($world['building']));

        // Assert
        expect([$features, DB::table('building_subscriptions')->count()])->toBe([['module.billing', 'module.gas_supply'], 0]);
    });

    it('are not told to an organization without access to the building', function () {
        // Arrange
        $world = entitledBuilding();
        readFeaturesAs(TestRecords::organization());

        // Act
        $features = featuresOf($world['building']);

        // Assert
        expect($features)->toBe([]);
    });

    it('are told to the platform without a switch', function () {
        // Arrange
        $world = entitledBuilding();
        useAppRole();
        setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => '']);

        // Act
        $features = array_keys(featuresOf($world['building']));

        // Assert
        expect($features)->toBe(['module.billing', 'module.gas_supply']);
    });

    it('answer one code', function (string $feature, bool $expected) {
        // Arrange
        $world = entitledBuilding(['module.billing']);
        readFeaturesAs($world['organization']);

        // Act
        $has = DB::selectOne('select building_has_feature(?, ?) as has', [$world['building'], $feature])->has;

        // Assert
        expect($has)->toBe($expected);
    })->with([['module.billing', true], ['module.gas_supply', false]]);
});

function moveSubscriptionTo(int $subscriptionId, string $status): void
{
    DB::table('building_subscriptions')->where('id', $subscriptionId)->update(['status' => $status]);
}
