<?php

/**
 * Who writes meters, readings and reconciliation (owner decision D83, design
 * V7.52): the permission in the row's building (through its parent where it
 * has no building column), the building's owner or a building_manager grant
 * (meter_reader: readings only), and the fixed parents of a row. Runs as the
 * runtime role.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

/** The metering tables, in the order the tests report them. */
const METERING_TABLES = [
    'meters', 'meter_assignments', 'meter_occupancy_assignments', 'meter_events', 'reading_periods',
    'meter_readings', 'meter_reading_revisions', 'reading_approvals', 'meter_reconciliations',
];

/** What a building manager writes (D83): all of it but revising an approved reading. */
const METERING_MANAGER_TABLES = [
    'meters', 'meter_assignments', 'meter_occupancy_assignments', 'meter_events', 'reading_periods',
    'meter_readings', 'reading_approvals', 'meter_reconciliations',
];

/**
 * An owner organization with two buildings, one row of each metering table
 * in the first, and what a new row needs (a free meter, a second period, a
 * person to name, made before the test switches to the runtime role).
 *
 * @return array{organization: int, building: int, other: int, otherMeter: int, otherPeriod: int, meter: int, freeMeter: int, mainMeter: int, flat: int, occupancy: int, assignment: int, period: int, nextPeriod: int, unreconciledPeriod: int, reading: int, person: int, rows: array<string, int>}
 */
function meteringWorld(): array
{
    $organizationId = TestRecords::organization();
    [$buildingId, $otherId] = [TestRecords::building($organizationId), TestRecords::building($organizationId)];
    $flatId = TestRecords::flat($buildingId);
    $occupancyId = TestRecords::occupancy($flatId, '2025-01-01', ['valid_to' => '2025-12-31']);
    $meterId = TestRecords::meter($buildingId);
    $mainMeterId = TestRecords::meter($buildingId, ['meter_type' => 'main']);
    $assignmentId = TestRecords::meterAssignment($meterId, $flatId, '2025-01-01', ['valid_to' => '2025-12-31']);
    $periodId = TestRecords::readingPeriod($buildingId, 1);
    $readingId = TestRecords::approvedMeterReading($periodId, $meterId);
    $personId = TestRecords::user();
    [$reconciledId] = TestRecords::reconcilablePeriod($buildingId, 8, $mainMeterId);
    [$unreconciledId] = TestRecords::reconcilablePeriod($buildingId, 9, $mainMeterId);

    return [
        'organization' => $organizationId,
        'building' => $buildingId,
        'other' => $otherId,
        'otherMeter' => TestRecords::meter($otherId),
        'otherPeriod' => TestRecords::readingPeriod($otherId, 1),
        'meter' => $meterId,
        'freeMeter' => TestRecords::meter($buildingId),
        'mainMeter' => $mainMeterId,
        'flat' => $flatId,
        'occupancy' => $occupancyId,
        'assignment' => $assignmentId,
        'period' => $periodId,
        'nextPeriod' => TestRecords::readingPeriod($buildingId, 2),
        'unreconciledPeriod' => $unreconciledId,
        'reading' => $readingId,
        'person' => $personId,
        'rows' => [
            'meters' => $meterId,
            'meter_assignments' => $assignmentId,
            'meter_occupancy_assignments' => TestRecords::meterOccupancyAssignment($assignmentId, $occupancyId, '2025-01-01', ['valid_to' => '2025-12-31']),
            'meter_events' => (int) DB::table('meter_events')->insertGetId(['meter_id' => $meterId, 'event_type' => 'installed', 'event_at' => '2025-01-01']),
            'reading_periods' => $periodId,
            'meter_readings' => $readingId,
            'meter_reading_revisions' => (int) DB::table('meter_reading_revisions')->insertGetId(meteringRevisionRow($readingId, 1, $personId)),
            'reading_approvals' => (int) DB::table('reading_approvals')->insertGetId([
                'meter_reading_id' => $readingId, 'reviewer_user_id' => $personId, 'decision' => 'approved',
            ]),
            'meter_reconciliations' => (int) DB::table('meter_reconciliations')->insertGetId([
                'building_id' => $buildingId, 'reading_period_id' => $reconciledId, 'main_meter_id' => $mainMeterId,
                'main_consumption' => 100, 'submeter_total' => 96, 'variance' => 4,
            ]),
        ],
    ];
}

/**
 * Without a person the current user is filled in.
 *
 * @return array<string, mixed>
 */
function meteringRevisionRow(int $readingId, int $revisionNo, ?int $personId = null): array
{
    return [
        'meter_reading_id' => $readingId, 'revision_no' => $revisionNo, 'previous_reading' => 0, 'current_reading' => 11,
        'consumption' => 11, 'submitted_by' => $personId, 'reason' => 'Misread digit',
    ];
}

/**
 * A new row of the table in the first building of the world.
 *
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function newMeteringRow(string $table, array $world): array
{
    return match ($table) {
        'meters' => ['building_id' => $world['building'], 'meter_number' => 'NEW-1', 'meter_type' => 'sub_meter', 'measurement_unit' => 'm3'],
        'meter_assignments' => ['meter_id' => $world['freeMeter'], 'flat_id' => $world['flat'], 'building_id' => $world['building'], 'valid_from' => '2026-02-01'],
        'meter_occupancy_assignments' => [
            'meter_assignment_id' => $world['assignment'], 'flat_occupancy_id' => $world['occupancy'], 'flat_id' => $world['flat'],
            'valid_from' => '2025-06-01', 'valid_to' => '2025-12-31', 'opening_reading' => 0, 'is_billing_responsible' => false,
        ],
        'meter_events' => ['meter_id' => $world['meter'], 'event_type' => 'verified', 'event_at' => '2026-02-01'],
        'reading_periods' => ['building_id' => $world['building'], 'period_year' => 2026, 'period_month' => 3, 'starts_on' => '2026-03-01', 'ends_on' => '2026-03-31'],
        'meter_readings' => [
            'reading_period_id' => $world['period'], 'building_id' => $world['building'], 'meter_id' => $world['freeMeter'],
            'previous_reading' => 0, 'current_reading' => 5, 'meter_factor_snapshot' => 1, 'consumption' => 5, 'reading_taken_at' => '2026-01-31',
            'idempotency_key' => (string) Str::uuid7(),
        ],
        'meter_reading_revisions' => meteringRevisionRow($world['reading'], 2),
        'reading_approvals' => ['meter_reading_id' => $world['reading'], 'decision' => 'correction_requested', 'reason' => 'Blurred photo'],
        'meter_reconciliations' => [
            'building_id' => $world['building'], 'reading_period_id' => $world['unreconciledPeriod'], 'main_meter_id' => $world['mainMeter'],
            'main_consumption' => 100, 'submeter_total' => 96, 'variance' => 4,
        ],
    };
}

/**
 * A new user with the role, working in the organization as the runtime role.
 * A building role is held in the given building only.
 */
function workOnMetersAs(?string $role, int $organizationId, int $buildingId): void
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

/** Whether the metering write passes; a refusal by a rule is false, anything else is thrown. */
function meteringWritePasses(Closure $write): bool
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
 * The metering tables the current user both adds to and changes in the
 * world's first building.
 *
 * @param  array<string, mixed>  $world
 * @return list<string>
 */
function meteringTablesWritten(array $world): array
{
    return array_values(array_filter(METERING_TABLES, function (string $table) use ($world): bool {
        $added = meteringWritePasses(fn () => DB::table($table)->insert(newMeteringRow($table, $world)));
        $changed = meteringWritePasses(fn () => DB::table($table)->where('id', $world['rows'][$table])->update(['is_active' => false]));
        expect($changed)->toBe($added, "{$table}: adding and changing differ");

        return $added;
    }));
}

describe('the metering records of a building', function () {
    it('are added and changed by the roles that manage them', function (?string $role, array $expected) {
        // Arrange
        $world = meteringWorld();
        workOnMetersAs($role, $world['organization'], $world['building']);

        // Act
        $written = meteringTablesWritten($world);

        // Assert
        expect($written)->toBe($expected);
    })->with([
        'a member without a role' => [null, []],
        'organization admin' => ['organization.admin', METERING_TABLES],
        'gas vendor staff' => ['organization.vendor_staff', []],
        'building manager' => ['building.manager', METERING_MANAGER_TABLES],
        'caretaker' => ['building.caretaker', ['meter_readings']],
        'super admin' => ['platform.super_admin', []],
    ]);

    it('are not written by a manager of another building', function () {
        // Arrange
        $world = meteringWorld();
        workOnMetersAs('building.manager', $world['organization'], $world['other']);

        // Act
        $written = meteringTablesWritten($world);

        // Assert
        expect($written)->toBe([]);
    });

    it('are written by a grantee only as far as its grant says', function (string $accessRole, array $expected) {
        // Arrange
        $world = meteringWorld();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($world['building'], $granteeId, ['access_role' => $accessRole]);
        workOnMetersAs('organization.admin', $granteeId, $world['building']);

        // Act
        $written = meteringTablesWritten($world);

        // Assert
        expect($written)->toBe($expected);
    })->with([
        'building manager' => ['building_manager', METERING_TABLES],
        'meter reader' => ['meter_reader', ['meter_readings']],
        'gas vendor' => ['gas_vendor', []],
        'auditor' => ['auditor', []],
        'read only' => ['read_only', []],
    ]);

    it('name the permission that is missing', function () {
        // Arrange
        $world = meteringWorld();
        workOnMetersAs('building.caretaker', $world['organization'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('meters')->insert(newMeteringRow('meters', $world)))
            ->toThrow(QueryException::class, 'meters new row: insert needs permission meter.manage');
    });

    it('stay with their parent', function (string $table, string $column, string $target) {
        // Arrange
        $world = meteringWorld();
        workOnMetersAs('organization.admin', $world['organization'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table($table)->where('id', $world['rows'][$table])->update([$column => $world[$target]]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        'a meter' => ['meters', 'building_id', 'other'],
        'a meter placed on a flat' => ['meter_assignments', 'meter_id', 'freeMeter'],
        'the meter of an event' => ['meter_events', 'meter_id', 'freeMeter'],
        'a reading period' => ['reading_periods', 'building_id', 'other'],
        'the meter of a reading' => ['meter_readings', 'meter_id', 'freeMeter'],
        'the period of a reading' => ['meter_readings', 'reading_period_id', 'nextPeriod'],
        'the main meter of a reconciliation' => ['meter_reconciliations', 'main_meter_id', 'freeMeter'],
    ]);

    it('keep the type of a meter', function () {
        // Arrange
        $world = meteringWorld();
        workOnMetersAs('organization.admin', $world['organization'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('meters')->where('id', $world['meter'])->update(['meter_type' => 'common_area']))
            ->toThrow(QueryException::class, 'meter_type can no longer change');
    });
});
