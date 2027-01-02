<?php

/**
 * The permission lookup app_current_user_permissions() and the generic rule
 * LifecycleSchema::requirePermission() (owner decision D62-2, design V7.30),
 * the rule on the fixture tables: a permit needs building_membership.assign
 * in its building to be added or removed and organization.update to be
 * changed; a note needs building_membership.view in its permit's building.
 * A write made by another rule's trigger is left to that rule (D72).
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

/**
 * A new organization with a building and a member holding the given
 * organization roles.
 *
 * @return array{organization: int, building: int, user: int, membership: int}
 */
function permissionWorld(string ...$roles): array
{
    $organizationId = TestRecords::organization();
    $userId = TestRecords::user();
    $membershipId = TestRecords::membership($organizationId, $userId);
    foreach ($roles as $role) {
        TestRecords::membershipRole($membershipId, $role);
    }

    return [
        'organization' => $organizationId,
        'building' => TestRecords::building($organizationId),
        'user' => $userId,
        'membership' => $membershipId,
    ];
}

/**
 * @param  array{organization: int, user: int}  $world
 */
function workAs(array $world): void
{
    setDatabaseContext(['user_id' => $world['user'], 'organization_id' => $world['organization']]);
    useAppRole();
}

/**
 * @return list<string>
 */
function currentPermissions(?int $buildingId = null): array
{
    $codes = array_map(fn ($row) => $row->code, DB::select('select app_current_user_permissions(?) as code', [$buildingId]));
    sort($codes);

    return $codes;
}

function newPermit(int $buildingId): int
{
    return (int) DB::table('lifecycle_test_permits')->insertGetId(['building_id' => $buildingId, 'note' => 'first']);
}

describe('the permissions of the current user', function () {
    it('are those of their organization roles in the context organization', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        workAs($world);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe(['billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view', 'gas_supply.view', 'membership.view', 'meter.view', 'occupancy.view', 'organization.view', 'reading.view', 'reconciliation.view', 'role.view', 'tariff.view']);
    });

    it('join the permissions of all their roles', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff', 'organization.test_role');
        DB::table('platform_user_roles')->insert(['user_id' => $world['user'], 'role_id' => TestRecords::roleId('platform.super_admin')]);
        TestRecords::membershipRole(TestRecords::member($world['organization']), 'organization.admin');
        workAs($world);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([
            'audit.view', 'billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view',
            'gas_supply.view', 'membership.assign_role', 'membership.view', 'meter.view', 'occupancy.view', 'organization.create', 'organization.view',
            'ownership.view', 'platform.catalogue.manage', 'platform.license.manage', 'platform.organization_directory', 'platform.organization_switch',
            'platform.subscription.manage', 'platform.subscription.view', 'platform.two_factor_reset', 'platform_role.assign', 'reading.view',
            'reconciliation.view', 'recycle_bin.restore', 'recycle_bin.view', 'role.view', 'setup.view', 'subscription.view', 'tariff.view',
        ]);
    });

    it('leave out roles of another organization', function () {
        // Arrange
        $world = permissionWorld();
        $otherId = TestRecords::organization();
        TestRecords::membershipRole(TestRecords::membership($otherId, $world['user']), 'organization.admin');
        workAs($world);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('are none without an organization context', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        setDatabaseContext(['user_id' => $world['user'], 'organization_id' => '']);
        useAppRole();

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('are none without a user', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        setDatabaseContext(['user_id' => '', 'organization_id' => $world['organization']]);
        useAppRole();

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('include platform roles in no organization', function () {
        // Arrange
        $userId = TestRecords::user();
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
        useAppRole();

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([
            'audit.view', 'billing.view', 'building.view', 'building_access.view', 'building_membership.view', 'customer.view', 'flat.view',
            'gas_supply.view', 'membership.assign_role', 'membership.view', 'meter.view', 'occupancy.view', 'organization.create', 'organization.view',
            'ownership.view', 'platform.catalogue.manage', 'platform.license.manage', 'platform.organization_directory', 'platform.organization_switch',
            'platform.subscription.manage', 'platform.subscription.view', 'platform.two_factor_reset', 'platform_role.assign', 'reading.view',
            'reconciliation.view', 'recycle_bin.restore', 'recycle_bin.view', 'role.view', 'setup.view', 'subscription.view', 'tariff.view',
        ]);
    });

    it('lose an organization role while the membership is not active', function (string $table, array $change) {
        // Arrange
        $world = permissionWorld('organization.admin');
        $key = $table === 'organizations' ? ['id' => $world['organization']] : ['id' => $world['membership']];
        DB::table($table)->where($key)->update($change);
        workAs($world);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    })->with([
        'membership suspended' => ['organization_memberships', ['status' => 'suspended']],
        'membership switched off' => ['organization_memberships', ['is_active' => false]],
        'organization suspended' => ['organizations', ['status' => 'suspended']],
    ]);

    it('hold no organization role through an invitation', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $userId, 'invited'), 'organization.admin');
        workAs(['organization' => $organizationId, 'user' => $userId]);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('lose a role that is switched off', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        DB::table('membership_roles')->where('membership_id', $world['membership'])->update(['is_active' => false]);
        workAs($world);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('lose a platform role that is switched off', function () {
        // Arrange
        $userId = TestRecords::user();
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        DB::table('platform_user_roles')->where('user_id', $userId)->update(['is_active' => false]);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
        useAppRole();

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('lose everything once the user is switched off', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        DB::table('users')->where('id', $world['user'])->update(['is_active' => false]);
        workAs($world);

        // Act
        $codes = currentPermissions();

        // Assert
        expect($codes)->toBe([]);
    });

    it('add building roles only in their building', function () {
        // Arrange
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        $otherBuildingId = TestRecords::building($world['organization']);
        workAs($world);

        // Act
        $codes = [currentPermissions($world['building']), currentPermissions($otherBuildingId), currentPermissions()];

        // Assert
        expect($codes)->toBe([[
            'billing.manage', 'billing.view', 'building.view', 'building_membership.assign', 'building_membership.view', 'customer.manage', 'customer.view', 'flat.manage',
            'flat.view', 'gas_supply.record', 'gas_supply.view', 'meter.manage', 'meter.view', 'meter_reading.approve', 'occupancy.manage', 'occupancy.view', 'organization.view',
            'ownership.view', 'payment.record', 'reading.submit', 'reading.view', 'reading_period.approve', 'reading_period.manage', 'reconciliation.review',
            'reconciliation.view', 'setup.manage', 'setup.view', 'tariff.manage', 'tariff.view',
        ], [], []]);
    });

    it('drop a building role once the building membership is not in force', function (array $change) {
        // Arrange
        $world = permissionWorld();
        $buildingMembershipId = TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        DB::table('building_memberships')->where('id', $buildingMembershipId)->update($change);
        workAs($world);

        // Act
        $codes = currentPermissions($world['building']);

        // Assert
        expect($codes)->toBe([]);
    })->with([
        'invited' => [['status' => 'invited']],
        'suspended' => [['status' => 'suspended']],
        'switched off' => [['is_active' => false]],
        'ended' => [['valid_from' => now()->subMonth(), 'valid_to' => now()->subMinute()]],
        'not started' => [['valid_from' => now()->addDay()]],
    ]);

    it('drop a building role once its building role is switched off', function () {
        // Arrange
        $world = permissionWorld();
        $buildingMembershipId = TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        DB::table('building_membership_roles')->where('building_membership_id', $buildingMembershipId)->update(['is_active' => false]);
        workAs($world);

        // Act
        $codes = currentPermissions($world['building']);

        // Assert
        expect($codes)->toBe([]);
    });

    it('drop a building role once the organization loses access to the building', function () {
        // Arrange
        $world = permissionWorld();
        $grantedId = TestRecords::building();
        $grantId = TestRecords::accessGrant($grantedId, $world['organization']);
        TestRecords::buildingRole($world['membership'], $grantedId, 'building.manager');
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'revoked']);
        workAs($world);

        // Act
        $codes = currentPermissions($grantedId);

        // Assert
        expect($codes)->toBe([]);
    });

    it('drop a building role of another membership of the user', function () {
        // Arrange
        $world = permissionWorld();
        $otherId = TestRecords::organization();
        $otherMembershipId = TestRecords::membership($otherId, $world['user']);
        TestRecords::accessGrant($world['building'], $otherId);
        TestRecords::buildingRole($otherMembershipId, $world['building'], 'building.manager');
        workAs($world);

        // Act
        $codes = currentPermissions($world['building']);

        // Assert
        expect($codes)->toBe([]);
    });

    it('answer one code', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        workAs($world);

        // Act
        $answers = DB::selectOne("select app_current_user_has_permission('role.view') as held, app_current_user_has_permission('membership.invite') as missing");

        // Assert
        expect([$answers->held, $answers->missing])->toBe([true, false]);
    });
});

describe('a write under the rule', function () {
    it('is allowed with the permission in the row\'s building', function () {
        // Arrange
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        workAs($world);

        // Act
        $id = newPermit($world['building']);

        // Assert
        expect(DB::table('lifecycle_test_permits')->where('id', $id)->exists())->toBeTrue();
    });

    it('is allowed with the permission from an organization role', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        workAs($world);

        // Act
        $id = newPermit($world['building']);

        // Assert
        expect(DB::table('lifecycle_test_permits')->where('id', $id)->exists())->toBeTrue();
    });

    it('is refused without the permission', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        workAs($world);

        // Act & Assert
        expect(fn () => newPermit($world['building']))
            ->toThrow(QueryException::class, "lifecycle_test_permits new row: insert needs permission building_membership.assign (user {$world['user']})");
    });

    it('is refused with the permission in another building only', function () {
        // Arrange
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        $otherBuildingId = TestRecords::building($world['organization']);
        workAs($world);

        // Act & Assert
        expect(fn () => newPermit($otherBuildingId))->toThrow(QueryException::class, 'needs permission building_membership.assign');
    });

    it('is refused without a user', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        setDatabaseContext(['user_id' => '', 'organization_id' => $world['organization']]);
        useAppRole();

        // Act & Assert
        expect(fn () => newPermit($world['building']))->toThrow(QueryException::class, 'needs permission building_membership.assign (user none)');
    });

    it('needs the update permission to change a row', function () {
        // Arrange
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        workAs($world);
        $id = newPermit($world['building']);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_permits')->where('id', $id)->update(['note' => 'second']))
            ->toThrow(QueryException::class, "lifecycle_test_permits {$id}: update needs permission organization.update");
    });

    it('changes a row with the update permission', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        workAs($world);
        $id = newPermit($world['building']);

        // Act
        DB::table('lifecycle_test_permits')->where('id', $id)->update(['note' => 'second']);

        // Assert
        expect(DB::table('lifecycle_test_permits')->where('id', $id)->value('note'))->toBe('second');
    });

    it('needs the permission to remove a row', function () {
        // Arrange
        $world = permissionWorld();
        $id = newPermit($world['building']);
        workAs($world);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_permits')->where('id', $id)->delete())
            ->toThrow(QueryException::class, "lifecycle_test_permits {$id}: delete needs permission building_membership.assign");
    });

    it('takes the building from the parent row', function () {
        // Arrange
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        $ownPermitId = newPermit($world['building']);
        $otherPermitId = newPermit(TestRecords::building($world['organization']));
        workAs($world);

        // Act
        DB::table('lifecycle_test_permit_notes')->insert(['permit_id' => $ownPermitId, 'note' => 'checked']);

        // Assert
        expect(fn () => DB::table('lifecycle_test_permit_notes')->insert(['permit_id' => $otherPermitId, 'note' => 'checked']))
            ->toThrow(QueryException::class, 'lifecycle_test_permit_notes new row: insert needs permission building_membership.view');
    });

    it('leaves a write made inside another trigger to the rule that made it', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        setDatabaseContext(['user_id' => $world['user'], 'organization_id' => $world['organization']]);
        $permitId = newPermit($world['building']);
        useAppRole();

        // Act
        DB::table('lifecycle_test_permit_notes')->insert(['permit_id' => $permitId, 'note' => 'copy: checked']);

        // Assert
        expect(DB::table('lifecycle_test_permits')->where('id', $permitId)->value('note'))->toBe('copy: checked');
    });

    it('still checks the same change made directly', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        setDatabaseContext(['user_id' => $world['user'], 'organization_id' => $world['organization']]);
        $permitId = newPermit($world['building']);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_permits')->where('id', $permitId)->update(['note' => 'copy: checked']))
            ->toThrow(QueryException::class, 'needs permission organization.update');
    });

    it('checks hiding a row as the caller\'s delete', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        $permitId = (int) DB::table('lifecycle_test_soft_permits')->insertGetId(['note' => 'first']);
        workAs($world);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_soft_permits')->where('id', $permitId)->delete())
            ->toThrow(QueryException::class, "lifecycle_test_soft_permits {$permitId}: delete needs permission organization.update");
    });

    it('hides a row with the permission', function () {
        // Arrange
        $world = permissionWorld('organization.admin');
        $permitId = (int) DB::table('lifecycle_test_soft_permits')->insertGetId(['note' => 'first']);
        workAs($world);

        // Act
        DB::table('lifecycle_test_soft_permits')->where('id', $permitId)->delete();

        // Assert
        expect(DB::table('lifecycle_test_soft_permits')->where('id', $permitId)->value('is_deleted'))->toBeTrue();
    });

    it('checks restoring a hidden row as the caller\'s delete', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        $tagId = (int) DB::table('lifecycle_test_soft_tags')->insertGetId(['note' => 'first']);
        DB::table('lifecycle_test_soft_tags')->where('id', $tagId)->delete();
        workAs($world);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_soft_tags')->where('id', $tagId)->update(['is_deleted' => false, 'deleted_at' => null]))
            ->toThrow(QueryException::class, "lifecycle_test_soft_tags {$tagId}: delete needs permission organization.update");
    });

    it('checks the soft delete of a rule named for DELETE only', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        $tagId = (int) DB::table('lifecycle_test_soft_tags')->insertGetId(['note' => 'first']);
        workAs($world);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_soft_tags')->where('id', $tagId)->delete())
            ->toThrow(QueryException::class, 'needs permission organization.update');
    });

    it('leaves other changes free under a rule named for DELETE only', function () {
        // Arrange
        $world = permissionWorld('organization.vendor_staff');
        $tagId = (int) DB::table('lifecycle_test_soft_tags')->insertGetId(['note' => 'first']);
        workAs($world);

        // Act
        DB::table('lifecycle_test_soft_tags')->where('id', $tagId)->update(['note' => 'second', 'is_deleted' => false]);

        // Assert
        expect(DB::table('lifecycle_test_soft_tags')->where('id', $tagId)->value('note'))->toBe('second');
    });

    it('passes with the maintenance override', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $buildingId = operatorBuilding($operator, operatorOrganization($operator));
        $operator->select("select set_config('app.maintenance_override', 'on', true), set_config('app.lifecycle_reason', ?, true)", ['Permit on paper']);

        // Act
        $id = $operator->table('lifecycle_test_permits')->insertGetId(['building_id' => $buildingId]);

        // Assert
        try {
            expect($operator->table('lifecycle_test_permits')->where('id', $id)->exists())->toBeTrue();
        } finally {
            $operator->rollBack();
        }
    });

    it('binds the maintenance role without the override', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => $operator->table('lifecycle_test_permit_notes')->insert(['permit_id' => 1]))
                ->toThrow(QueryException::class, 'needs permission building_membership.view (user none)');
        } finally {
            $operator->rollBack();
        }
    });

    it('does not bind the table owner (migrations)', function () {
        // Arrange: the fixture super admin holds no building_membership.assign
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();
        $buildingId = (int) $owner->table('buildings')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'tenant_organization_id' => operatorOrganization($owner),
            'code' => 'OWN-BLD',
            'name' => 'Owner building',
        ]);

        // Act
        $id = $owner->table('lifecycle_test_permits')->insertGetId(['building_id' => $buildingId]);

        // Assert
        try {
            expect($owner->table('lifecycle_test_permits')->where('id', $id)->exists())->toBeTrue();
        } finally {
            $owner->rollBack();
        }
    });

    it('does not bind the BYPASSRLS test login', function () {
        // Arrange
        $buildingId = TestRecords::building();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);

        // Act
        $id = newPermit($buildingId);

        // Assert
        expect(DB::table('lifecycle_test_permits')->where('id', $id)->exists())->toBeTrue();
    });
});

describe('a rule that names no building', function () {
    it('does not count a role in a building', function () {
        // Arrange: a manager holds flat.manage in their building; the rule on marks names none
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        workAs($world);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_soft_marks')->insert(['note' => 'first']))
            ->toThrow(QueryException::class, 'insert needs permission flat.manage');
    });

    it('counts a role in any building once it says so', function () {
        // Arrange
        $world = permissionWorld();
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        workAs($world);

        // Act
        DB::table('lifecycle_test_soft_labels')->insert(['note' => 'first']);

        // Assert
        expect(DB::table('lifecycle_test_soft_labels')->pluck('note')->all())->toBe(['first']);
    });
});

describe('the rule', function () {
    it('names its trigger after the table and code', function () {
        // Arrange: the fixture rules

        // Act
        $triggers = DB::table('pg_trigger')->whereRaw("tgrelid = 'lifecycle_test_permits'::regclass")
            ->where('tgname', 'like', '%\_perm\_%')->orderBy('tgname')->pluck('tgname')->all();

        // Assert
        expect($triggers)->toBe(['trg_lifecycle_test_permits_perm_building_membership_assign', 'trg_lifecycle_test_permits_perm_organization_update']);
    });

    it('refuses wrong arguments', function (array $arguments, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::requirePermission(...$arguments, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unregistered table' => [['public_id_test_records', 'role.view', ['INSERT']], 'Table public_id_test_records is not registered in lifecycle_entities'],
        'unknown permission' => [['lifecycle_test_permits', 'permit.print', ['INSERT']], 'Permission permit.print is not in the catalogue'],
        'no operation' => [['lifecycle_test_permits', 'role.view', []], 'Operations must be INSERT, UPDATE or DELETE'],
        'unknown operation' => [['lifecycle_test_permits', 'role.view', ['TRUNCATE']], 'Operations must be INSERT, UPDATE or DELETE'],
        'unknown building column' => [['lifecycle_test_permits', 'role.view', ['INSERT'], 'nope'], 'Table lifecycle_test_permits has no BIGINT column nope'],
        'text building column' => [['lifecycle_test_permits', 'role.view', ['INSERT'], 'note'], 'Table lifecycle_test_permits has no BIGINT column note'],
        'parent without building' => [['lifecycle_test_permit_notes', 'role.view', ['INSERT'], 'id', 'lifecycle_test_permit_notes'], 'Parent table lifecycle_test_permit_notes needs a building_id column'],
        'parent without column' => [['lifecycle_test_permit_notes', 'role.view', ['INSERT'], null, 'lifecycle_test_permits'], 'Parent table lifecycle_test_permits needs a building_id column'],
        'name too long' => [['lifecycle_test_permit_notes', 'platform.organization_switch', ['INSERT']], 'Trigger name trg_lifecycle_test_permit_notes_perm_platform_organization_switch is longer than 63 characters'],
    ]);

    it('is not open to the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => DB::select("select lifecycle_require_permission('lifecycle_test_permits', 'role.view', '{INSERT}')"))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_require_permission');
    });
});
