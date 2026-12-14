<?php

/**
 * The RBAC matrix through the policies (design 01 §12.2, D62): each role may
 * do exactly what its permissions say, only on records of the request's
 * organization; a record of another organization is out of reach whatever
 * the user holds there (no IDOR), and platform staff switched in only read
 * and give roles.
 */

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\Tenancy\OrganizationMembership;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\TestRecords;

/**
 * Two organizations with a building and a member each; the actor works in
 * the first as the given role (an organization role, a building role in its
 * building, or a platform super admin switched in). The actor is also an
 * admin of the second organization, so nothing there comes from holding
 * nothing.
 *
 * @return array{actor: User, own: Organization, other: Organization, ownBuilding: Building, otherBuilding: Building,
 *               secondBuilding: Building, ownMember: OrganizationMembership, otherMember: OrganizationMembership}
 */
function policyWorld(string $role): array
{
    $ownId = TestRecords::organization();
    $otherId = TestRecords::organization();
    $actor = User::factory()->create();
    $switch = $role === 'platform.super_admin';
    if ($switch) {
        DB::table('platform_user_roles')->insert(['user_id' => $actor->id, 'role_id' => TestRecords::roleId($role)]);
    }
    $actorMembershipId = $switch ? null : TestRecords::membership($ownId, $actor->id);
    $ownBuildingId = TestRecords::building($ownId);
    if (str_starts_with($role, 'organization.')) {
        TestRecords::membershipRole((int) $actorMembershipId, $role);
    } elseif (str_starts_with($role, 'building.')) {
        TestRecords::buildingRole((int) $actorMembershipId, $ownBuildingId, $role);
    }
    TestRecords::membershipRole(TestRecords::membership($otherId, $actor->id), 'organization.admin');

    $world = [
        'actor' => $actor,
        'own' => Organization::query()->findOrFail($ownId),
        'other' => Organization::query()->findOrFail($otherId),
        'ownBuilding' => Building::query()->findOrFail($ownBuildingId),
        'otherBuilding' => Building::query()->findOrFail(TestRecords::building($otherId)),
        'secondBuilding' => Building::query()->findOrFail(TestRecords::building($ownId)),
        'ownMember' => OrganizationMembership::query()->findOrFail(TestRecords::member($ownId)),
        'otherMember' => OrganizationMembership::query()->findOrFail(TestRecords::member($otherId)),
    ];

    useAppRole();
    $database = app(DatabaseContext::class);
    $database->put('user_id', $actor->id);
    $database->put('organization_id', $ownId);
    app(TenantContext::class)->enterOrganization($world['own'], platformSwitch: $switch);
    test()->actingAs($actor);

    return $world;
}

/**
 * Every check the matrix covers, as [ability, record key or model class].
 */
const POLICY_CHECKS = [
    'view own organization' => ['view', 'own'],
    'update own organization' => ['update', 'own'],
    'create an organization' => ['create', Organization::class],
    'list members' => ['viewAny', OrganizationMembership::class],
    'view a member' => ['view', 'ownMember'],
    'invite a member' => ['create', OrganizationMembership::class],
    'suspend a member' => ['update', 'ownMember'],
    'give a member a role' => ['assignRole', 'ownMember'],
    'work in own building' => ['view', 'ownBuilding'],
    'work in a second building' => ['view', 'secondBuilding'],
];

/**
 * @param  array<string, mixed>  $world
 * @return array<string, bool>
 */
function policyAnswers(array $world): array
{
    $answers = [];
    foreach (POLICY_CHECKS as $name => [$ability, $target]) {
        $answers[$name] = Gate::allows($ability, $world[$target] ?? $target);
    }

    return $answers;
}

describe('the RBAC matrix', function () {
    it('allows each role exactly its checks', function (string $role, array $allowed) {
        // Arrange
        $world = policyWorld($role);

        // Act
        $answers = policyAnswers($world);

        // Assert
        expect(array_keys(array_filter($answers)))->toBe($allowed);
    })->with([
        'organization admin' => ['organization.admin', [
            'view own organization', 'update own organization', 'list members', 'view a member', 'invite a member',
            'suspend a member', 'give a member a role', 'work in own building', 'work in a second building',
        ]],
        'gas vendor staff' => ['organization.vendor_staff', [
            'view own organization', 'list members', 'view a member', 'work in own building', 'work in a second building',
        ]],
        'building manager' => ['building.manager', ['work in own building']],
        'caretaker' => ['building.caretaker', ['work in own building']],
        'member without a role' => ['organization.test_role', []],
        'super admin switched in (reads and gives roles)' => ['platform.super_admin', [
            'view own organization', 'list members', 'view a member', 'give a member a role', 'work in own building', 'work in a second building',
        ]],
    ]);

    it('lets a member see their own membership', function () {
        // Arrange
        $world = policyWorld('organization.test_role');
        $own = OrganizationMembership::query()->where('user_id', $world['actor']->id)->where('organization_id', $world['own']->id)->firstOrFail();

        // Act
        $allowed = Gate::allows('view', $own);

        // Assert
        expect($allowed)->toBeTrue();
    });

    it('keeps everyone out of a building that is not available', function () {
        // Arrange
        $world = policyWorld('organization.admin');
        DB::statement('reset role');
        DB::table('buildings')->where('id', $world['ownBuilding']->id)->update(['status' => 'suspended']);
        useAppRole();

        // Act
        $allowed = Gate::allows('view', $world['ownBuilding']);

        // Assert
        expect($allowed)->toBeFalse();
    });

    it('counts a building role in the context building for organization checks', function () {
        // Arrange
        $world = policyWorld('building.manager');
        app(TenantContext::class)->enterBuilding($world['ownBuilding']);

        // Act
        $allowed = Gate::allows('view', $world['own']);

        // Assert
        expect($allowed)->toBeTrue();
    });
});

describe('records of another organization (IDOR)', function () {
    it('are out of reach for an admin of that organization working elsewhere', function (string $ability, string $target) {
        // Arrange
        $world = policyWorld('organization.admin');

        // Act
        $allowed = Gate::allows($ability, $world[$target]);

        // Assert
        expect($allowed)->toBeFalse();
    })->with([
        'view the organization' => ['view', 'other'],
        'update the organization' => ['update', 'other'],
        'view a member' => ['view', 'otherMember'],
        'suspend a member' => ['update', 'otherMember'],
        'give a member a role' => ['assignRole', 'otherMember'],
        'work in its building' => ['view', 'otherBuilding'],
    ]);

    it('include a building that only a grant to the organization opened, once the grant ends', function () {
        // Arrange
        $world = policyWorld('organization.admin');
        DB::statement('reset role');
        $grantId = TestRecords::accessGrant($world['otherBuilding']->id, $world['own']->id);
        useAppRole();
        $before = Gate::allows('view', $world['otherBuilding']);
        DB::statement('reset role');
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'revoked']);
        useAppRole();

        // Act
        $after = Gate::allows('view', $world['otherBuilding']);

        // Assert
        expect([$before, $after])->toBe([true, false]);
    });

    it('are out of reach without an organization context', function () {
        // Arrange
        $world = policyWorld('organization.admin');
        app(TenantContext::class)->enterOrganization(null);
        app(DatabaseContext::class)->put('organization_id', '');

        // Act
        $answers = policyAnswers($world);

        // Assert
        expect(array_filter($answers))->toBe([]);
    });

    it('are out of reach for another user than the request\'s', function () {
        // Arrange
        $world = policyWorld('organization.admin');
        $other = User::factory()->create();

        // Act
        $allowed = Gate::forUser($other)->allows('view', $world['ownBuilding']);

        // Assert
        expect($allowed)->toBeFalse();
    });
});
