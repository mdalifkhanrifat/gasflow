<?php

/**
 * The permissions of the request's user in the application (D62): the codes
 * of the database lookup, every code a Gate ability, view codes only while
 * platform staff are switched into an organization.
 */

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Authorization\Permissions;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\TestRecords;

/**
 * A member of a new organization (with a building) holding the given
 * organization roles.
 *
 * @return array{user: User, organization: int, building: int, membership: int}
 */
function requestMember(string ...$roles): array
{
    $organizationId = TestRecords::organization();
    $user = User::factory()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    foreach ($roles as $role) {
        TestRecords::membershipRole($membershipId, $role);
    }
    $buildingId = TestRecords::building($organizationId);

    return ['user' => $user, 'organization' => $organizationId, 'building' => $buildingId, 'membership' => $membershipId];
}

/**
 * The member works in their organization as the request's user, under the runtime role.
 *
 * @param  array{user: User, organization: int}  $world
 */
function workAsRequestMember(array $world): void
{
    useAppRole();
    $database = app(DatabaseContext::class);
    $database->put('user_id', $world['user']->id);
    $database->put('organization_id', $world['organization']);
    test()->actingAs($world['user']);
}

describe('the permissions of the request\'s user', function () {
    it('are the codes of their roles in the context organization', function () {
        // Arrange
        $world = requestMember('organization.vendor_staff');
        workAsRequestMember($world);

        // Act
        $codes = app(Permissions::class)->codes();

        // Assert
        expect($codes)->toBe(['billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view', 'gas_supply.view', 'membership.view', 'meter.view', 'occupancy.view', 'organization.view', 'reading.view', 'reconciliation.view', 'role.view', 'tariff.view']);
    });

    it('add the building roles of the given building', function () {
        // Arrange
        $world = requestMember();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.caretaker');
        workAsRequestMember($world);

        // Act
        $codes = app(Permissions::class)->codes(Building::query()->findOrFail($world['building']));

        // Assert
        expect($codes)->toBe(['building.view', 'flat.view', 'meter.view', 'organization.view', 'reading.submit', 'reading.view', 'setup.view']);
    });

    it('add the building roles of the context building without one', function () {
        // Arrange
        $world = requestMember();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.caretaker');
        app(TenantContext::class)->enterBuilding(Building::query()->findOrFail($world['building']));
        workAsRequestMember($world);

        // Act
        $codes = app(Permissions::class)->codes();

        // Assert
        expect($codes)->toBe(['building.view', 'flat.view', 'meter.view', 'organization.view', 'reading.submit', 'reading.view', 'setup.view']);
    });

    it('keep only view codes while platform staff are switched in', function () {
        // Arrange
        $world = requestMember('organization.admin');
        app(TenantContext::class)->enterOrganization(Organization::query()->findOrFail($world['organization']), platformSwitch: true);
        workAsRequestMember($world);

        // Act
        $codes = app(Permissions::class)->codes();

        // Assert
        expect($codes)->toBe([
            'audit.view', 'billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view',
            'gas_supply.view', 'membership.assign_role', 'membership.view', 'meter.view', 'occupancy.view', 'organization.view', 'ownership.view', 'reading.view',
            'reconciliation.view', 'recycle_bin.view', 'role.view', 'setup.view', 'subscription.view', 'tariff.view',
        ]);
    });

    it('are read once per request and context', function () {
        // Arrange
        $world = requestMember('organization.admin');
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'app_current_user_permissions') ? 1 : 0;
        });
        workAsRequestMember($world);

        // Act
        app(Permissions::class)->holds('membership.view');
        app(Permissions::class)->holds('membership.invite');

        // Assert
        expect($reads)->toBe(1);
    });

    it('are read again for another organization', function () {
        // Arrange
        $world = requestMember('organization.admin');
        $otherId = TestRecords::organization();
        workAsRequestMember($world);
        app(Permissions::class)->codes();

        // Act
        app(DatabaseContext::class)->put('organization_id', $otherId);
        $codes = app(Permissions::class)->codes();

        // Assert
        expect($codes)->toBe([]);
    });
});

describe('a permission code as a Gate ability', function () {
    it('is allowed when held', function () {
        // Arrange
        $world = requestMember('organization.admin');
        workAsRequestMember($world);

        // Act
        $allowed = Gate::forUser($world['user'])->allows('membership.invite');

        // Assert
        expect($allowed)->toBeTrue();
    });

    it('is denied when not held', function () {
        // Arrange
        $world = requestMember('organization.vendor_staff');
        workAsRequestMember($world);

        // Act
        $allowed = Gate::forUser($world['user'])->allows('membership.invite');

        // Assert
        expect($allowed)->toBeFalse();
    });

    it('is checked in the given building', function () {
        // Arrange
        $world = requestMember();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        $otherId = TestRecords::building($world['organization']);
        workAsRequestMember($world);

        // Act
        $answers = [
            Gate::forUser($world['user'])->allows('building_membership.assign', Building::query()->findOrFail($world['building'])),
            Gate::forUser($world['user'])->allows('building_membership.assign', Building::query()->findOrFail($otherId)),
        ];

        // Assert
        expect($answers)->toBe([true, false]);
    });

    it('is allowed for a held code of more than two parts', function () {
        // Arrange
        $user = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        useAppRole();
        app(DatabaseContext::class)->put('user_id', $user->id);
        $this->actingAs($user);

        // Act
        $answers = [
            Gate::forUser($user)->allows('platform.catalogue.manage'),
            Gate::forUser($user)->allows('platform.subscription.view'),
        ];

        // Assert
        expect($answers)->toBe([true, true]);
    });

    it('is denied for a code of more than two parts that is not held', function () {
        // Arrange
        $world = requestMember('organization.admin');
        workAsRequestMember($world);

        // Act
        $allowed = Gate::forUser($world['user'])->allows('platform.catalogue.manage');

        // Assert
        expect($allowed)->toBeFalse();
    });

    it('is denied for anyone but the request\'s user', function () {
        // Arrange
        $world = requestMember('organization.admin');
        $other = User::factory()->create();
        workAsRequestMember($world);

        // Act
        $allowed = Gate::forUser($other)->allows('membership.invite');

        // Assert
        expect($allowed)->toBeFalse();
    });

    it('leaves other abilities to their gate or policy', function () {
        // Arrange
        $world = requestMember();
        Gate::define('see-the-test-page', fn () => true);
        workAsRequestMember($world);

        // Act
        $allowed = Gate::forUser($world['user'])->allows('see-the-test-page');

        // Assert
        expect($allowed)->toBeTrue();
    });
});
