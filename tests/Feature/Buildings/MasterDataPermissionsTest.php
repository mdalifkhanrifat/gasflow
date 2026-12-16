<?php

/**
 * Who writes buildings, flats, customers, occupancies, ownership, gas
 * vendors and setup (owner decision D81, design V7.44): the permission in the
 * row's building, the building's owner or a building_manager grant, the fixed
 * parent of a row, and module.system_setup. Runs as the runtime role.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

/** The tables whose rows belong to a building. */
const BUILDING_RECORD_TABLES = [
    'flats', 'flat_occupancies', 'building_ownerships', 'building_vendor_assignments', 'pipeline_zones', 'building_setup_tasks',
];

/**
 * An owner organization with two buildings on a plan with system setup, one
 * row of each table in the first, and a flat and customer to place.
 *
 * @return array{organization: int, building: int, other: int, flat: int, otherFlat: int, customer: int, rows: array<string, int>}
 */
function masterDataWorld(): array
{
    $organizationId = TestRecords::organization();
    $versionId = TestRecords::activePlanVersion(null, '2026-01-01', ['module.billing', 'module.system_setup']);
    $buildings = [TestRecords::building($organizationId), TestRecords::building($organizationId)];
    foreach ($buildings as $buildingId) {
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => $versionId]);
    }
    $flatId = TestRecords::flat($buildings[0]);

    return [
        'organization' => $organizationId,
        'building' => $buildings[0],
        'other' => $buildings[1],
        'flat' => $flatId,
        'otherFlat' => TestRecords::flat($buildings[1]),
        'customer' => TestRecords::customer($organizationId),
        'rows' => [
            'flats' => $flatId,
            'flat_occupancies' => TestRecords::occupancy($flatId, '2025-01-01', ['valid_to' => '2025-12-31']),
            'building_ownerships' => (int) DB::table('building_ownerships')->insertGetId([
                'building_id' => $buildings[0], 'owner_name' => 'Karim', 'valid_from' => '2025-01-01',
            ]),
            'building_vendor_assignments' => TestRecords::vendorAssignment($buildings[0], '2025-01-01', ['valid_to' => '2025-12-31', 'status' => 'ended']),
            'pipeline_zones' => TestRecords::pipelineZone($buildings[0]),
            'building_setup_tasks' => TestRecords::setupTask($buildings[0]),
        ],
    ];
}

/**
 * A new user with the role, working in the organization as the runtime role.
 * A building role is held in the given building only.
 */
function workWithRole(?string $role, int $organizationId, int $buildingId): void
{
    $userId = TestRecords::user();
    if ($role === 'platform.super_admin') {
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::roleId($role)]);
    } else {
        $membershipId = TestRecords::membership($organizationId, $userId);
        match (true) {
            $role === null => null,
            str_starts_with($role, 'building.') => TestRecords::buildingRole($membershipId, $buildingId, $role),
            default => TestRecords::membershipRole($membershipId, $role),
        };
    }
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
    useAppRole();
}

/**
 * A new row of the table in the first building of the world.
 *
 * @param  array{building: int, flat: int, customer: int}  $world
 * @return array<string, mixed>
 */
function newMasterDataRow(string $table, array $world): array
{
    return match ($table) {
        'flats' => ['building_id' => $world['building'], 'code' => 'NEW-1'],
        'flat_occupancies' => ['flat_id' => $world['flat'], 'customer_id' => $world['customer'], 'occupancy_type' => 'tenant', 'valid_from' => '2026-02-01'],
        'building_ownerships' => ['building_id' => $world['building'], 'owner_name' => 'Salma', 'valid_from' => '2026-02-01'],
        'building_vendor_assignments' => ['building_id' => $world['building'], 'vendor_organization_id' => $world['vendor'] ?? $world['organization'], 'valid_from' => '2026-02-01'],
        'pipeline_zones' => ['building_id' => $world['building'], 'code' => 'NEW-1', 'name' => 'North riser'],
        'building_setup_tasks' => ['building_id' => $world['building'], 'setup_area_code' => 'pipeline', 'title' => 'Check the riser'],
    };
}

/** Whether the write passes; a refusal by a rule is false, anything else is thrown. */
function writePasses(Closure $write): bool
{
    try {
        DB::transaction($write);

        return true;
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('42501', $exception->getMessage());

        return false;
    }
}

/**
 * @param  list<string>  $tables
 * @return list<string>
 */
function tablesWritten(array $tables, array $world): array
{
    return array_values(array_filter($tables, function (string $table) use ($world): bool {
        $added = writePasses(fn () => DB::table($table)->insert(newMasterDataRow($table, $world)));
        $changed = writePasses(fn () => DB::table($table)->where('id', $world['rows'][$table])->update(['is_active' => false]));
        expect($changed)->toBe($added, "{$table}: adding and changing differ");

        return $added;
    }));
}

/**
 * @return array<string, mixed>
 */
function newCustomer(int $organizationId): array
{
    return ['public_id' => strtolower((string) Str::ulid()), 'tenant_organization_id' => $organizationId, 'customer_code' => 'NEW-1', 'full_name' => 'Nasrin'];
}

describe('the records of a building', function () {
    it('are added and changed by the roles that manage them', function (?string $role, array $expected) {
        // Arrange
        $world = masterDataWorld();
        workWithRole($role, $world['organization'], $world['building']);

        // Act
        $written = tablesWritten(BUILDING_RECORD_TABLES, $world);

        // Assert
        expect($written)->toBe($expected);
    })->with([
        'a member without a role' => [null, []],
        'organization admin' => ['organization.admin', BUILDING_RECORD_TABLES],
        'gas vendor staff' => ['organization.vendor_staff', []],
        'building manager' => ['building.manager', ['flats', 'flat_occupancies', 'pipeline_zones', 'building_setup_tasks']],
        'caretaker' => ['building.caretaker', []],
        'super admin' => ['platform.super_admin', []],
    ]);

    it('are not written by a manager of another building', function () {
        // Arrange
        $world = masterDataWorld();
        workWithRole('building.manager', $world['organization'], $world['other']);

        // Act
        $written = tablesWritten(BUILDING_RECORD_TABLES, $world);

        // Assert
        expect($written)->toBe([]);
    });

    it('are written by a grantee only as far as its grant says', function (string $accessRole, array $expected) {
        // Arrange
        $world = masterDataWorld();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($world['building'], $granteeId, ['access_role' => $accessRole]);
        $world['customer'] = TestRecords::customer($granteeId);
        $world['vendor'] = $granteeId;
        workWithRole('organization.admin', $granteeId, $world['building']);

        // Act
        $written = tablesWritten(BUILDING_RECORD_TABLES, $world);

        // Assert
        expect($written)->toBe($expected);
    })->with([
        'building manager' => ['building_manager', ['flats', 'flat_occupancies', 'pipeline_zones', 'building_setup_tasks']],
        'gas vendor' => ['gas_vendor', []],
        'meter reader' => ['meter_reader', []],
        'auditor' => ['auditor', []],
        'read only' => ['read_only', []],
    ]);

    it('place only a customer of the organization the writer works in', function () {
        // Arrange
        $world = masterDataWorld();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($world['building'], $granteeId, ['access_role' => 'building_manager']);
        workWithRole('organization.admin', $granteeId, $world['building']);

        // Act & Assert
        expect(fn () => DB::table('flat_occupancies')->insert(newMasterDataRow('flat_occupancies', $world)))
            ->toThrow(QueryException::class, "customers {$world['customer']} belongs to organization {$world['organization']}");
    });

    it('are hidden only by who manages them', function (?string $role, bool $hidden) {
        // Arrange
        $world = masterDataWorld();
        workWithRole($role, $world['organization'], $world['building']);

        // Act
        writePasses(fn () => DB::table('flats')->where('id', $world['flat'])->delete());

        // Assert
        expect(DB::table('flats')->where('id', $world['flat'])->value('is_deleted'))->toBe($hidden);
    })->with([
        'caretaker' => ['building.caretaker', false],
        'building manager' => ['building.manager', true],
    ]);

    it('name the permission that is missing', function () {
        // Arrange
        $world = masterDataWorld();
        workWithRole('building.caretaker', $world['organization'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('flats')->insert(newMasterDataRow('flats', $world)))
            ->toThrow(QueryException::class, 'flats new row: insert needs permission flat.manage');
    });

    it('stay with their parent', function (string $table, string $column, string $target) {
        // Arrange
        $world = masterDataWorld();
        workWithRole('organization.admin', $world['organization'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table($table)->where('id', $world['rows'][$table])->update([$column => $world[$target]]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        'a flat' => ['flats', 'building_id', 'other'],
        'the flat of an occupancy' => ['flat_occupancies', 'flat_id', 'otherFlat'],
        'the customer of an occupancy' => ['flat_occupancies', 'customer_id', 'customer'],
        'an owner' => ['building_ownerships', 'building_id', 'other'],
        'a gas vendor' => ['building_vendor_assignments', 'building_id', 'other'],
        'a pipeline zone' => ['pipeline_zones', 'building_id', 'other'],
        'a setup task' => ['building_setup_tasks', 'building_id', 'other'],
    ]);
});

describe('buildings', function () {
    it('are added and changed by the organization admin only', function (?string $role, bool $expected) {
        // Arrange
        $world = masterDataWorld();
        workWithRole($role, $world['organization'], $world['building']);

        // Act
        $written = [
            writePasses(fn () => DB::table('buildings')->insert([
                'public_id' => strtolower((string) Str::ulid()), 'tenant_organization_id' => $world['organization'], 'code' => 'NEW-1', 'name' => 'New',
            ])),
            writePasses(fn () => DB::table('buildings')->where('id', $world['building'])->update(['name' => 'Renamed'])),
        ];

        // Assert
        expect($written)->toBe([$expected, $expected]);
    })->with([
        'a member without a role' => [null, false],
        'organization admin' => ['organization.admin', true],
        'gas vendor staff' => ['organization.vendor_staff', false],
        'building manager' => ['building.manager', false],
        'caretaker' => ['building.caretaker', false],
        'super admin' => ['platform.super_admin', false],
    ]);
});

describe('customers', function () {
    it('are added and changed by the admin and by a manager of any building', function (?string $role, bool $expected) {
        // Arrange
        $world = masterDataWorld();
        workWithRole($role, $world['organization'], $world['other']);

        // Act
        $written = [
            writePasses(fn () => DB::table('customers')->insert(newCustomer($world['organization']))),
            writePasses(fn () => DB::table('customers')->where('id', $world['customer'])->update(['phone' => '01700000000'])),
        ];

        // Assert
        expect($written)->toBe([$expected, $expected]);
    })->with([
        'a member without a role' => [null, false],
        'organization admin' => ['organization.admin', true],
        'gas vendor staff' => ['organization.vendor_staff', false],
        'building manager' => ['building.manager', true],
        'caretaker' => ['building.caretaker', false],
        'super admin' => ['platform.super_admin', false],
    ]);

    it('are not written by a manager whose place has ended', function () {
        // Arrange
        $world = masterDataWorld();
        $userId = TestRecords::user();
        $placementId = TestRecords::buildingRole(TestRecords::membership($world['organization'], $userId), $world['building'], 'building.manager');
        DB::table('building_memberships')->where('id', $placementId)->update(['status' => 'revoked']);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $world['organization']]);
        useAppRole();

        // Act
        $written = writePasses(fn () => DB::table('customers')->insert(newCustomer($world['organization'])));

        // Assert
        expect($written)->toBeFalse();
    });

    it('are not written by a manager in another organization', function () {
        // Arrange
        $world = masterDataWorld();
        $userId = TestRecords::user();
        TestRecords::buildingRole(TestRecords::membership($world['organization'], $userId), $world['building'], 'building.manager');
        $otherId = TestRecords::organization();
        TestRecords::membership($otherId, $userId);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $otherId]);
        useAppRole();

        // Act
        $written = writePasses(fn () => DB::table('customers')->insert(newCustomer($otherId)));

        // Assert
        expect($written)->toBeFalse();
    });
});

describe('system setup', function () {
    it('needs the module in the building\'s plan', function (string $table) {
        // Arrange
        $organizationId = TestRecords::organization();
        $world = ['building' => TestRecords::building($organizationId), 'flat' => 0, 'customer' => 0];
        workWithRole('organization.admin', $organizationId, $world['building']);

        // Act & Assert
        expect(fn () => DB::table($table)->insert(newMasterDataRow($table, $world)))
            ->toThrow(QueryException::class, 'has no module.system_setup in its subscription');
    })->with(['pipeline_zones', 'building_setup_tasks']);
});
