<?php

/**
 * Reading building subscriptions (design V7.37/V7.41, D77): the platform
 * lists every one with its building and owner, without an organization
 * context; an organization's holder of subscription.view lists those of the
 * buildings it owns; a grantee and everyone else see none. Under row-level
 * security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

dataset('subscription layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

/**
 * A new platform user with the given platform role and the two-factor it may require.
 */
function subscriptionPlatformUser(string $role = 'platform.super_admin'): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId($role)]);

    return $user;
}

/**
 * A new active member of the organization with the given organization role.
 */
function subscriptionMember(int $organizationId, string $role = 'organization.admin'): User
{
    $user = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);

    return $user;
}

/**
 * Signs the user in (in the organization's context when given) and, under
 * row-level security, ends the arrange as the runtime role.
 */
function readSubscriptionsAs(User $user, bool $rowLevelSecurity = true, ?int $organizationId = null): void
{
    test()->actingAs($user);
    if ($organizationId !== null) {
        test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    }
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

function subscriptionPublicId(string $table, int $id): string
{
    return (string) DB::table($table)->where('id', $id)->value('public_id');
}

function subscriptionPlanCode(int $versionId): string
{
    return (string) DB::table('plan_versions')->join('saas_plans', 'saas_plans.id', '=', 'plan_versions.saas_plan_id')
        ->where('plan_versions.id', $versionId)->value('saas_plans.code');
}

/**
 * @return list<string> the building codes of the listed subscriptions, in order
 */
function listedSubscriptionBuildings(string $url): array
{
    return array_column(array_column(test()->getJson($url)->assertOk()->json('data'), 'building'), 'code');
}

describe('the platform listing', function () {
    it('shows a subscription of an organization the platform does not belong to, with its building, owner and plan', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization(['code' => 'PADMA', 'name' => 'Padma Gas']);
        $buildingId = TestRecords::building($organizationId, ['code' => 'LAKE-1', 'name' => 'Lake View', 'city' => 'Dhaka']);
        $versionId = TestRecords::activePlanVersion(overrides: ['trial_days' => 14, 'price' => '1500.00']);
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => $versionId]);
        $building = ['id' => subscriptionPublicId('buildings', $buildingId), 'code' => 'LAKE-1', 'name' => 'Lake View', 'city' => 'Dhaka', 'is_deleted' => false];
        $owner = ['id' => subscriptionPublicId('organizations', $organizationId), 'code' => 'PADMA', 'name' => 'Padma Gas'];
        $planCode = subscriptionPlanCode($versionId);
        readSubscriptionsAs(subscriptionPlatformUser(), $rowLevelSecurity);

        // Act
        $response = test()->getJson('/api/v1/platform/subscriptions');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0', fn (array $row): bool => $row['id'] === $subscriptionId
            && $row['status'] === 'trial' && $row['is_running'] === true && $row['trial_ends_at'] !== null
            && $row['building'] === $building
            && $row['organization'] === $owner
            && $row['plan']['code'] === $planCode
            && $row['version']['id'] === $versionId && $row['version']['price'] === '1500.00' && $row['version']['trial_days'] === 14);
    })->with('subscription layers');

    it('keeps ended subscriptions, newest first', function () {
        // Arrange
        $buildingId = TestRecords::building(null, ['code' => 'OLD']);
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => 'cancelled', 'starts_at' => now()->subMonths(2)]);
        TestRecords::buildingSubscription(['building_id' => TestRecords::building(null, ['code' => 'NEW']), 'starts_at' => now()]);
        readSubscriptionsAs(subscriptionPlatformUser());

        // Act
        $codes = listedSubscriptionBuildings('/api/v1/platform/subscriptions');

        // Assert
        expect($codes)->toBe(['NEW', 'OLD']);
    });

    it('counts the subscriptions of the whole platform per status beside the page', function () {
        // Arrange
        TestRecords::buildingSubscription(['status' => 'active']);
        TestRecords::buildingSubscription(['status' => 'active']);
        TestRecords::buildingSubscription(['status' => 'cancelled']);
        readSubscriptionsAs(subscriptionPlatformUser());

        // Act
        $response = test()->getJson('/api/v1/platform/subscriptions?per_page=10&filter[status]=cancelled');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('summary.statuses', ['active' => 2, 'cancelled' => 1]);
    });

    it('gives one building\'s history through the building filter', function () {
        // Arrange
        $buildingId = TestRecords::building(null, ['code' => 'MINE']);
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => 'cancelled', 'starts_at' => now()->subMonth()]);
        TestRecords::buildingSubscription(['building_id' => $buildingId]);
        TestRecords::buildingSubscription(['building_id' => TestRecords::building(null, ['code' => 'OTHER'])]);
        $publicId = subscriptionPublicId('buildings', $buildingId);
        readSubscriptionsAs(subscriptionPlatformUser());

        // Act
        $codes = listedSubscriptionBuildings('/api/v1/platform/subscriptions?filter[building]='.$publicId);

        // Assert
        expect($codes)->toBe(['MINE', 'MINE']);
    });

    it('filters by plan and finds the owner by name', function () {
        // Arrange
        $owner = TestRecords::organization(['name' => 'Meghna Housing']);
        $versionId = TestRecords::activePlanVersion();
        TestRecords::buildingSubscription(['building_id' => TestRecords::building($owner, ['code' => 'HIT']), 'plan_version_id' => $versionId]);
        TestRecords::buildingSubscription(['building_id' => TestRecords::building($owner, ['code' => 'OTHER-PLAN'])]);
        TestRecords::buildingSubscription(['building_id' => TestRecords::building(null, ['code' => 'OTHER-OWNER']), 'plan_version_id' => $versionId]);
        $planCode = subscriptionPlanCode($versionId);
        readSubscriptionsAs(subscriptionPlatformUser());

        // Act
        $codes = listedSubscriptionBuildings('/api/v1/platform/subscriptions?search=meghna&filter[plan]='.$planCode);

        // Assert
        expect($codes)->toBe(['HIT']);
    });

    it('names a deleted building in its history', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => 'cancelled']);
        DB::table('buildings')->where('id', $buildingId)->delete();
        readSubscriptionsAs(subscriptionPlatformUser());

        // Act
        $response = test()->getJson('/api/v1/platform/subscriptions');

        // Assert
        $response->assertOk()->assertJsonPath('data.0.building.is_deleted', true);
    });

    it('is refused to an organization admin, even for its own buildings', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::buildingSubscription(['building_id' => TestRecords::building($organizationId)]);
        readSubscriptionsAs(subscriptionMember($organizationId), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/platform/subscriptions');

        // Assert
        $response->assertForbidden();
    })->with('subscription layers');

    it('is refused to a platform user without platform.subscription.view', function () {
        // Arrange
        TestRecords::buildingSubscription();
        readSubscriptionsAs(subscriptionPlatformUser('platform.test_role'));

        // Act
        $response = test()->getJson('/api/v1/platform/subscriptions');

        // Assert
        $response->assertForbidden();
    });
});

describe('the owner listing', function () {
    it('shows the subscriptions of the buildings it owns, not another\'s or a granted one, without an owner', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::buildingSubscription(['building_id' => TestRecords::building($organizationId, ['code' => 'OWN'])]);
        $granted = TestRecords::building(null, ['code' => 'GRANTED']);
        TestRecords::accessGrant($granted, $organizationId);
        TestRecords::buildingSubscription(['building_id' => $granted]);
        TestRecords::buildingSubscription(['building_id' => TestRecords::building(null, ['code' => 'ELSEWHERE'])]);
        readSubscriptionsAs(subscriptionMember($organizationId), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/subscriptions');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.building.code', 'OWN')
            ->assertJsonMissingPath('data.0.organization');
    })->with('subscription layers');

    it('refuses the organization filter of the platform', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        readSubscriptionsAs(subscriptionMember($organizationId), organizationId: $organizationId);

        // Act
        $response = test()->getJson('/api/v1/subscriptions?filter[organization]=x');

        // Assert
        $response->assertUnprocessable();
    });

    it('is refused to the platform without an organization context', function () {
        // Arrange
        TestRecords::buildingSubscription();
        readSubscriptionsAs(subscriptionPlatformUser());

        // Act
        $response = test()->getJson('/api/v1/subscriptions');

        // Assert
        $response->assertForbidden();
    });

    it('is refused to a member without subscription.view', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::buildingSubscription(['building_id' => TestRecords::building($organizationId)]);
        readSubscriptionsAs(subscriptionMember($organizationId, 'organization.vendor_staff'), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/subscriptions');

        // Assert
        $response->assertForbidden();
    })->with('subscription layers');
});
