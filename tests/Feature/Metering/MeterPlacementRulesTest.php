<?php

/**
 * Meters, where they sit and what happened to them (Phase 7C, design V7.54):
 * an active type, one meter per flat, no new rows under deleted or ended
 * parents, nothing deleted that is still in use, placements and events
 * kept as written, and the meter's way from active to removed or replaced.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/** A flat with a sub-meter placed in it from 2026-01-01, open-ended. */
function placedMeterWorld(): array
{
    $buildingId = TestRecords::building();
    $flatId = TestRecords::flat($buildingId);
    $meterId = TestRecords::meter($buildingId);

    return [
        'building' => $buildingId,
        'flat' => $flatId,
        'meter' => $meterId,
        'assignment' => TestRecords::meterAssignment($meterId, $flatId, '2026-01-01', ['opening_reading' => 10]),
    ];
}

function recordMeterEvent(int $meterId, array $overrides = []): int
{
    return (int) DB::table('meter_events')->insertGetId([
        'meter_id' => $meterId, 'event_type' => 'installed', 'event_at' => '2026-01-01', ...$overrides,
    ]);
}

describe('a new meter', function () {
    it('refuses a switched-off type', function () {
        // Arrange
        DB::table('meter_type_catalog')->where('code', 'common_area')->update(['status' => 'inactive', 'is_active' => false]);

        // Act & Assert
        expect(fn () => TestRecords::meter(overrides: ['meter_type' => 'common_area']))
            ->toThrow(QueryException::class, 'meter_type_catalog common_area is inactive');
    });

    it('takes an active type', function () {
        // Act
        $meterId = TestRecords::meter(overrides: ['meter_type' => 'common_area']);

        // Assert
        expect(DB::table('meters')->where('id', $meterId)->value('meter_type'))->toBe('common_area');
    });

    it('keeps its meter when the type is switched off later', function () {
        // Arrange
        $meterId = TestRecords::meter(overrides: ['meter_type' => 'common_area']);
        DB::table('meter_type_catalog')->where('code', 'common_area')->update(['status' => 'inactive', 'is_active' => false]);

        // Act
        DB::table('meters')->where('id', $meterId)->update(['meter_number' => 'RENAMED-1']);

        // Assert
        expect(DB::table('meters')->where('id', $meterId)->value('meter_number'))->toBe('RENAMED-1');
    });

    it('is refused in a deleted building', function () {
        // Arrange
        $buildingId = TestRecords::building();
        DB::table('buildings')->where('id', $buildingId)->delete();

        // Act & Assert
        expect(fn () => TestRecords::meter($buildingId))
            ->toThrow(QueryException::class, 'meters cannot be added or restored: buildings '.$buildingId.' is deleted');
    });
});

describe('a flat', function () {
    it('has one meter on the same days', function () {
        // Arrange
        $world = placedMeterWorld();
        $otherMeterId = TestRecords::meter($world['building']);

        // Act & Assert
        expect(fn () => TestRecords::meterAssignment($otherMeterId, $world['flat'], '2026-03-01'))
            ->toThrow(QueryException::class, 'ex_meter_flat_assignment_no_overlap');
    });

    it('takes the next meter from the day after the last one ends', function () {
        // Arrange
        $world = placedMeterWorld();
        DB::table('meter_assignments')->where('id', $world['assignment'])->update(['valid_to' => '2026-06-30']);
        $nextMeterId = TestRecords::meter($world['building']);

        // Act
        TestRecords::meterAssignment($nextMeterId, $world['flat'], '2026-07-01');

        // Assert
        expect(DB::table('meter_assignments')->where('flat_id', $world['flat'])->count())->toBe(2);
    });

    it('does not limit meters without a flat', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::meterAssignment(TestRecords::meter($buildingId, ['meter_type' => 'main']), null, '2026-01-01');

        // Act
        TestRecords::meterAssignment(TestRecords::meter($buildingId, ['meter_type' => 'common_area']), null, '2026-01-01');

        // Assert
        expect(DB::table('meter_assignments')->where('building_id', $buildingId)->whereNull('flat_id')->count())->toBe(2);
    });
});

describe('a deleted parent', function () {
    it('refuses a placement in a deleted flat', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $flatId = TestRecords::flat($buildingId);
        DB::table('flats')->where('id', $flatId)->delete();

        // Act & Assert
        expect(fn () => TestRecords::meterAssignment(TestRecords::meter($buildingId), $flatId, '2026-01-01'))
            ->toThrow(QueryException::class, 'flats '.$flatId.' is deleted');
    });

    it('refuses a placement of a deleted meter', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $meterId = TestRecords::meter($buildingId);
        DB::table('meters')->where('id', $meterId)->delete();

        // Act & Assert
        expect(fn () => TestRecords::meterAssignment($meterId, TestRecords::flat($buildingId), '2026-01-01'))
            ->toThrow(QueryException::class, 'meters '.$meterId.' is deleted');
    });

    it('refuses an event of a deleted meter', function () {
        // Arrange
        $meterId = TestRecords::meter();
        DB::table('meters')->where('id', $meterId)->delete();

        // Act & Assert
        expect(fn () => recordMeterEvent($meterId))->toThrow(QueryException::class, 'meters '.$meterId.' is deleted');
    });
});

describe('a removed or replaced meter', function () {
    it('is not placed again', function (string $status) {
        // Arrange
        $buildingId = TestRecords::building();
        $meterId = TestRecords::meter($buildingId);
        DB::table('meters')->where('id', $meterId)->update(['status' => $status]);

        // Act & Assert
        expect(fn () => TestRecords::meterAssignment($meterId, TestRecords::flat($buildingId), '2026-01-01'))
            ->toThrow(QueryException::class, "meters {$meterId} is {$status}");
    })->with(['removed', 'replaced']);

    it('gets no new event', function () {
        // Arrange
        $meterId = TestRecords::meter();
        DB::table('meters')->where('id', $meterId)->update(['status' => 'removed']);

        // Act & Assert
        expect(fn () => recordMeterEvent($meterId, ['event_type' => 'verified']))
            ->toThrow(QueryException::class, "meters {$meterId} is removed");
    });

    it('still ends its last placement', function () {
        // Arrange
        $world = placedMeterWorld();
        DB::table('meters')->where('id', $world['meter'])->update(['status' => 'removed']);

        // Act
        DB::table('meter_assignments')->where('id', $world['assignment'])->update(['valid_to' => '2026-06-30', 'closing_reading' => 40]);

        // Assert
        expect(DB::table('meter_assignments')->where('id', $world['assignment'])->value('valid_to'))->toBe('2026-06-30');
    });
});

describe('deleting what is still in use', function () {
    it('refuses a building with meters', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::meter($buildingId);

        // Act & Assert
        expect(fn () => DB::table('buildings')->where('id', $buildingId)->delete())
            ->toThrow(QueryException::class, "buildings {$buildingId} cannot be deleted: it still has 1 meters");
    });

    it('refuses a meter with readings', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $meterId = TestRecords::meter($buildingId);
        TestRecords::meterReading(TestRecords::readingPeriod($buildingId), $meterId);

        // Act & Assert
        expect(fn () => DB::table('meters')->where('id', $meterId)->delete())
            ->toThrow(QueryException::class, "meters {$meterId} cannot be deleted: it still has 1 meter_readings");
    });

    it('refuses a meter or flat with a current placement', function (string $table, string $key) {
        // Arrange
        $world = placedMeterWorld();

        // Act & Assert
        expect(fn () => DB::table($table)->where('id', $world[$key])->delete())
            ->toThrow(QueryException::class, "{$table} {$world[$key]} cannot be deleted: it still has 1 meter_assignments");
    })->with([['meters', 'meter'], ['flats', 'flat']]);

    it('lets a meter go once its placement has ended', function () {
        // Arrange
        $world = placedMeterWorld();
        DB::table('meter_assignments')->where('id', $world['assignment'])->update(['valid_to' => '2026-01-31']);

        // Act
        DB::table('meters')->where('id', $world['meter'])->delete();

        // Assert
        expect((bool) DB::table('meters')->where('id', $world['meter'])->value('is_deleted'))->toBeTrue();
    });
});

describe('a placement', function () {
    it('keeps its first day and opening reading', function (string $column, string $value) {
        // Arrange
        $world = placedMeterWorld();

        // Act & Assert
        expect(fn () => DB::table('meter_assignments')->where('id', $world['assignment'])->update([$column => $value]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([['valid_from', '2025-01-01'], ['opening_reading', '5']]);

    it('writes its last day and closing reading once', function (string $column, string $first, string $second) {
        // Arrange
        $world = placedMeterWorld();
        DB::table('meter_assignments')->where('id', $world['assignment'])->update([$column => $first]);

        // Act & Assert
        expect(fn () => DB::table('meter_assignments')->where('id', $world['assignment'])->update([$column => $second]))
            ->toThrow(QueryException::class, $column);
    })->with([['valid_to', '2026-06-30', '2026-07-31'], ['closing_reading', '40', '45']]);
});

describe('a meter event', function () {
    it('is kept as written', function (string $column, string $value) {
        // Arrange
        $eventId = recordMeterEvent(TestRecords::meter(), ['reading_at_event' => 10, 'reason' => 'New flat']);

        // Act & Assert
        expect(fn () => DB::table('meter_events')->where('id', $eventId)->update([$column => $value]))
            ->toThrow(QueryException::class, 'can no longer change');
    })->with([['event_type', 'removed'], ['event_at', '2026-02-01'], ['reading_at_event', '12'], ['reason', 'Other']]);

    it('is recorded by the context user', function () {
        // Arrange
        $meterId = TestRecords::meter();
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act
        $eventId = recordMeterEvent($meterId);

        // Assert
        expect((int) DB::table('meter_events')->where('id', $eventId)->value('recorded_by'))->toBe($userId);
    });

    it('names no other recorder', function () {
        // Arrange
        $meterId = TestRecords::meter();
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => TestRecords::user()]);

        // Act & Assert
        expect(fn () => recordMeterEvent($meterId, ['recorded_by' => $otherId]))->toThrow(QueryException::class, 'recorded_by');
    });
});

describe('a meter status', function () {
    it('moves between active, inactive and faulty', function (string $from, string $to) {
        // Arrange
        $meterId = TestRecords::meter(overrides: ['status' => $from]);

        // Act
        DB::table('meters')->where('id', $meterId)->update(['status' => $to]);

        // Assert
        expect(DB::table('meters')->where('id', $meterId)->value('status'))->toBe($to);
    })->with([['active', 'inactive'], ['inactive', 'active'], ['active', 'faulty'], ['active', 'removed'], ['inactive', 'replaced']]);

    it('stays removed or replaced', function (string $from) {
        // Arrange
        $meterId = TestRecords::meter();
        DB::table('meters')->where('id', $meterId)->update(['status' => $from]);

        // Act & Assert
        expect(fn () => DB::table('meters')->where('id', $meterId)->update(['status' => 'active']))
            ->toThrow(QueryException::class);
    })->with(['removed', 'replaced']);
});

describe('declaring the parent status rule by key', function () {
    it('is not for the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::requireParentStatus('meters', parent: 'meter_type_catalog', foreignKey: 'meter_type',
            parentStatuses: ['active'], name: 'meter_type', parentKey: 'code'))
            ->toThrow(QueryException::class, 'permission denied');
    });

    it('refuses an unknown parent key', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::requireParentStatus('meters', parent: 'meter_type_catalog', foreignKey: 'meter_type',
            parentStatuses: ['active'], name: 'meter_type', parentKey: 'slug', connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'Column meter_type_catalog.slug does not exist');
    });
});

describe('the permission rule of a metering table', function () {
    it('runs before every other rule', function (string $table, string $code) {
        // Act
        $first = DB::table('pg_trigger')->whereRaw('tgrelid = ?::regclass', [$table])->where('tgisinternal', false)
            ->where('tgname', 'not like', 'trg\\_0_\\_%')->orderBy('tgname')->value('tgname');

        // Assert
        expect($first)->toBe("trg_{$table}_0_perm_{$code}");
    })->with([
        ['meters', 'meter_manage'], ['meter_assignments', 'meter_manage'], ['meter_events', 'meter_manage'],
        ['meter_occupancy_assignments', 'meter_manage'], ['reading_periods', 'reading_period_manage'], ['meter_readings', 'reading_submit'],
        ['meter_reading_revisions', 'meter_reading_revise'], ['reading_approvals', 'meter_reading_approve'],
        ['meter_reconciliations', 'reconciliation_review'], ['gas_supply_receipts', 'gas_supply_record'],
        ['tariff_versions', 'tariff_manage'], ['building_charge_rules', 'tariff_manage'], ['building_billing_settings', 'tariff_approve'],
        ['billing_cycles', 'billing_manage'], ['invoices', 'billing_manage'], ['invoice_lines', 'billing_manage'],
    ]);

    it('is what a caller without it hears first', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $buildingId = TestRecords::building($organizationId);
        DB::table('buildings')->where('id', $buildingId)->delete();
        $userId = TestRecords::user();
        TestRecords::membership($organizationId, $userId);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
        useAppRole();

        // Act & Assert
        expect(fn () => TestRecords::meter($buildingId))->toThrow(QueryException::class, 'needs permission meter.manage');
    });

    it('is declared first by migrations only', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::requirePermission('meters', 'meter.manage', ['INSERT', 'UPDATE'], 'building_id', first: true))
            ->toThrow(QueryException::class, 'permission denied');
    });
});
