<?php

/**
 * What the request's context may use follows the building's plan and the
 * license (D73-3): the feature:<code> middleware refuses a module route
 * without it, and GET /api/v1/me lists the features for the menus.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    // A license that names no feature, so the plan decides (the license tests name some).
    TestLicense::install($this->app, ['features' => []]);
    Route::middleware(['web', 'auth', 'feature:module.billing'])->get('/_test/billing', fn () => 'billing');
    Route::middleware(['web', 'auth', 'feature:module.billing,module.gas_supply'])->get('/_test/supply-billing', fn () => 'both');
});

/**
 * A new building of the organization, subscribed to a new plan with the
 * given features (none: no subscription).
 *
 * @param  list<string>  $features
 */
function entitlementBuilding(int $organizationId, array $features = ['module.billing']): int
{
    $buildingId = TestRecords::building($organizationId);

    if ($features !== []) {
        TestRecords::buildingSubscription([
            'building_id' => $buildingId,
            'plan_version_id' => TestRecords::activePlanVersion(features: $features),
            'status' => 'active',
        ]);
    }

    return $buildingId;
}

/**
 * A member of a new organization with an organization role, so they work in
 * all its buildings, with the organization's id.
 *
 * @return array{User, int}
 */
function entitlementMember(): array
{
    $organizationId = TestRecords::organization();
    $user = User::factory()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), 'organization.vendor_staff');

    return [$user, $organizationId];
}

function entitlementChooseBuilding(int $organizationId, int $buildingId): void
{
    test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => $buildingId]]);
}

function entitlementRequest(User $user, string $uri = '/_test/billing'): TestResponse
{
    useAppRole();

    return test()->actingAs($user)->getJson($uri);
}

describe('the feature middleware in a building', function () {
    it('lets the request through when the building\'s plan includes the feature', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId));

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertOk()->assertSee('billing');
    });

    it('refuses the request, naming the feature, when the building\'s plan lacks it', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementBuilding($organizationId);
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId, ['module.gas_supply']));

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertForbidden()->assertJson([
            'message' => __('subscriptions.feature_unavailable'),
            'reason' => 'feature_unavailable',
            'feature' => 'module.billing',
        ]);
    });

    it('refuses the request when the building\'s subscription has ended', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        $buildingId = TestRecords::building($organizationId);
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => 'cancelled']);
        entitlementChooseBuilding($organizationId, $buildingId);

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertForbidden()->assertJsonPath('reason', 'feature_unavailable');
    });

    it('needs every listed feature', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId));

        // Act
        $response = entitlementRequest($user, '/_test/supply-billing');

        // Assert
        $response->assertForbidden()->assertJsonPath('feature', 'module.gas_supply');
    });
});

describe('the feature middleware without a building', function () {
    it('lets the request through when a building the user works in has the feature', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementBuilding($organizationId, []);
        entitlementBuilding($organizationId);

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertOk();
    });

    it('refuses the request when only another organization\'s building has the feature', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementBuilding($organizationId, ['module.gas_supply']);
        entitlementBuilding(TestRecords::organization());

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertForbidden();
    });

    it('leaves out a building of the organization the user does not work in', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = User::factory()->create();
        $membershipId = TestRecords::membership($organizationId, $user->id);
        TestRecords::buildingRole($membershipId, entitlementBuilding($organizationId, ['module.gas_supply']), 'building.caretaker');
        entitlementBuilding($organizationId);

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertForbidden();
    });

    it('refuses the request outside an organization', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertForbidden()->assertJsonPath('reason', 'feature_unavailable');
    });
});

describe('the license', function () {
    it('switches off a feature the plan includes', function () {
        // Arrange
        TestLicense::install($this->app, ['features' => ['module.billing' => false, 'module.gas_supply' => true]]);
        [$user, $organizationId] = entitlementMember();
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId));

        // Act
        $response = entitlementRequest($user);

        // Assert
        $response->assertForbidden()->assertJsonPath('feature', 'module.billing');
    });

    it('allows only the features it names', function () {
        // Arrange
        TestLicense::install($this->app, ['features' => ['module.billing' => true]]);
        [$user, $organizationId] = entitlementMember();
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId, ['module.billing', 'module.gas_supply']));

        // Act
        $response = entitlementRequest($user, '/_test/supply-billing');

        // Assert
        $response->assertForbidden()->assertJsonPath('feature', 'module.gas_supply');
    });

    it('leaves the plan to decide when it names no feature', function () {
        // Arrange: beforeEach installs a license that names no feature
        [$user, $organizationId] = entitlementMember();
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId, ['module.billing', 'module.gas_supply']));

        // Act
        $response = entitlementRequest($user, '/_test/supply-billing');

        // Assert
        $response->assertOk()->assertSee('both');
    });
});

describe('the features in /me', function () {
    it('are those of the chosen building', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementBuilding($organizationId, ['module.system_setup']);
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId, ['module.gas_supply', 'module.billing']));

        // Act
        $features = entitlementRequest($user, '/api/v1/me')->assertOk()->json('data.features');

        // Assert
        expect($features)->toBe(['module.billing', 'module.gas_supply']);
    });

    it('are those of any building the user works in without a choice', function () {
        // Arrange
        [$user, $organizationId] = entitlementMember();
        entitlementBuilding($organizationId, ['module.system_setup']);
        entitlementBuilding($organizationId, ['module.billing', 'module.system_setup']);

        // Act
        $features = entitlementRequest($user, '/api/v1/me')->assertOk()->json('data.features');

        // Assert
        expect($features)->toBe(['module.billing', 'module.system_setup']);
    });

    it('leave out what the license switches off', function () {
        // Arrange
        TestLicense::install($this->app, ['features' => ['module.billing' => true, 'module.gas_supply' => false]]);
        [$user, $organizationId] = entitlementMember();
        entitlementChooseBuilding($organizationId, entitlementBuilding($organizationId, ['module.gas_supply', 'module.billing']));

        // Act
        $features = entitlementRequest($user, '/api/v1/me')->assertOk()->json('data.features');

        // Assert
        expect($features)->toBe(['module.billing']);
    });

    it('are none outside an organization', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        $features = entitlementRequest($user, '/api/v1/me')->assertOk()->json('data.features');

        // Assert
        expect($features)->toBe([]);
    });
});
