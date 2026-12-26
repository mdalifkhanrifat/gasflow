<?php

/**
 * Who a placed meter is billed to, over time (Phase 7D, design V7.55): a
 * handover lies inside its occupancy and its placement, is billed to an
 * owner or tenant, is kept as written, and is cancelled only while no
 * reading or invoice uses it.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->buildingId = TestRecords::building();
    $this->flatId = TestRecords::flat($this->buildingId);
    $this->meterId = TestRecords::meter($this->buildingId);
    $this->placementId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-02-01', ['opening_reading' => 10]);
    $this->occupancyId = TestRecords::occupancy($this->flatId, '2026-01-01');
});

function updateHandover(int $id, array $values): void
{
    DB::table('meter_occupancy_assignments')->where('id', $id)->update($values);
}

describe('the days of a handover', function () {
    it('do not start before the meter was placed', function () {
        // Act & Assert
        expect(fn () => TestRecords::meterOccupancyAssignment($this->placementId, $this->occupancyId, '2026-01-15'))
            ->toThrow(QueryException::class, "does not lie within meter_assignments {$this->placementId}");
    });

    it('do not start before the occupancy or after its last day', function (string $day) {
        // Arrange
        $occupancyId = TestRecords::occupancy($this->flatId, '2026-03-01', ['valid_to' => '2026-03-31']);

        // Act & Assert
        expect(fn () => TestRecords::meterOccupancyAssignment($this->placementId, $occupancyId, $day))
            ->toThrow(QueryException::class, "does not lie within flat_occupancies {$occupancyId}");
    })->with(['2026-02-28', '2026-04-01']);

    it('do not end after the occupancy', function () {
        // Arrange
        $occupancyId = TestRecords::occupancy($this->flatId, '2026-03-01', ['valid_to' => '2026-03-31']);

        // Act & Assert
        expect(fn () => TestRecords::meterOccupancyAssignment($this->placementId, $occupancyId, '2026-03-01', ['valid_to' => '2026-04-01']))
            ->toThrow(QueryException::class, 'does not lie within flat_occupancies');
    });

    it('may stay open past the last day planned for an active occupancy', function () {
        // Arrange
        $occupancyId = TestRecords::occupancy($this->flatId, '2026-03-01', ['valid_to' => '2026-12-31']);

        // Act
        $id = TestRecords::meterOccupancyAssignment($this->placementId, $occupancyId, '2026-03-01');

        // Assert
        expect(DB::table('meter_occupancy_assignments')->where('id', $id)->value('valid_to'))->toBeNull();
    });

    it('do not stay open on an ended occupancy', function () {
        // Arrange
        DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'ended', 'valid_to' => '2026-04-30']);

        // Act & Assert
        expect(fn () => TestRecords::meterOccupancyAssignment($this->placementId, $this->occupancyId, '2026-02-01'))
            ->toThrow(QueryException::class, 'does not lie within flat_occupancies');
    });

    it('may be entered later for an ended occupancy', function () {
        // Arrange
        DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'ended', 'valid_to' => '2026-04-30']);

        // Act
        $id = TestRecords::meterOccupancyAssignment($this->placementId, $this->occupancyId, '2026-02-01', ['valid_to' => '2026-04-30', 'closing_reading' => 40]);

        // Assert
        expect(DB::table('meter_occupancy_assignments')->where('id', $id)->value('closing_reading'))->toBe('40.000000');
    });
});

describe('an open handover', function () {
    beforeEach(function () {
        $this->handoverId = TestRecords::meterOccupancyAssignment($this->placementId, $this->occupancyId, '2026-02-01', ['opening_reading' => 10]);
    });

    it('keeps its occupancy from ending', function () {
        // Act & Assert
        expect(fn () => DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'ended', 'valid_to' => '2026-04-30']))
            ->toThrow(QueryException::class, '1 of its meter_occupancy_assignments would lie outside');
    });

    it('keeps its placement from ending', function () {
        // Act & Assert
        expect(fn () => DB::table('meter_assignments')->where('id', $this->placementId)->update(['valid_to' => '2026-04-30']))
            ->toThrow(QueryException::class, '1 of its meter_occupancy_assignments would lie outside');
    });

    it('lets the last day of its active occupancy be planned', function () {
        // Act
        DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['valid_to' => '2026-12-31']);

        // Assert
        expect(DB::table('flat_occupancies')->where('id', $this->occupancyId)->value('valid_to'))->toBe('2026-12-31');
    });

    it('lets both end once it has ended', function () {
        // Arrange
        updateHandover($this->handoverId, ['valid_to' => '2026-04-30', 'closing_reading' => 40]);

        // Act
        DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'ended', 'valid_to' => '2026-04-30']);
        DB::table('meter_assignments')->where('id', $this->placementId)->update(['valid_to' => '2026-04-30', 'closing_reading' => 40]);

        // Assert
        expect(DB::table('flat_occupancies')->where('id', $this->occupancyId)->value('status'))->toBe('ended')
            ->and(DB::table('meter_assignments')->where('id', $this->placementId)->value('valid_to'))->toBe('2026-04-30');
    });

    it('keeps its occupancy from being cancelled', function () {
        // Act & Assert
        expect(fn () => DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'cancelled']))
            ->toThrow(QueryException::class, "flat_occupancies {$this->occupancyId} cannot become cancelled");
    });

    it('keeps what it recorded', function (string $column, mixed $value) {
        // Act & Assert
        expect(fn () => updateHandover($this->handoverId, [$column => $value]))->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([['valid_from', '2026-02-15'], ['opening_reading', 99], ['is_billing_responsible', false]]);

    it('gets its end once', function (string $column, mixed $first, mixed $second) {
        // Arrange
        updateHandover($this->handoverId, [$column => $first]);

        // Act & Assert
        expect(fn () => updateHandover($this->handoverId, [$column => $second]))->toThrow(QueryException::class, $column);
    })->with([['valid_to', '2026-04-30', '2026-05-31'], ['closing_reading', 40, 60]]);
});

describe('the occupancy of a handover', function () {
    it('is an owner or tenant', function (string $type, bool $billed) {
        // Arrange
        $occupancyId = TestRecords::occupancy($this->flatId, '2026-02-01', ['occupancy_type' => $type]);
        $handOver = fn () => TestRecords::meterOccupancyAssignment($this->placementId, $occupancyId, '2026-02-01');

        // Act & Assert
        $billed
            ? expect($handOver())->toBeInt()
            : expect($handOver)->toThrow(QueryException::class, 'needs occupancy_type owner or tenant');
    })->with([['owner', true], ['tenant', true], ['authorized_contact', false]]);

    it('is not a cancelled one', function () {
        // Arrange
        DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'cancelled']);

        // Act & Assert
        expect(fn () => TestRecords::meterOccupancyAssignment($this->placementId, $this->occupancyId, '2026-02-01'))
            ->toThrow(QueryException::class, "flat_occupancies {$this->occupancyId} is cancelled");
    });
});

describe('a cancelled handover', function () {
    beforeEach(function () {
        $this->handoverId = TestRecords::meterOccupancyAssignment($this->placementId, $this->occupancyId, '2026-02-01', ['opening_reading' => 25]);
    });

    it('frees its days, its occupancy and its placement', function () {
        // Arrange
        updateHandover($this->handoverId, ['status' => 'cancelled']);

        // Act
        $nextId = TestRecords::meterOccupancyAssignment($this->placementId, TestRecords::occupancy($this->flatId, '2026-02-01'), '2026-02-01', ['valid_to' => '2026-02-28']);
        DB::table('flat_occupancies')->where('id', $this->occupancyId)->update(['status' => 'cancelled']);
        DB::table('meter_assignments')->where('id', $this->placementId)->update(['valid_to' => '2026-04-30']);

        // Assert
        expect($nextId)->toBeInt()
            ->and(DB::table('meter_assignments')->where('id', $this->placementId)->value('valid_to'))->toBe('2026-04-30');
    });

    it('no longer counts as a reading of the meter', function () {
        // Arrange
        $points = fn () => DB::table(DB::raw("meter_reading_points({$this->meterId})"))->where('point_on', '2026-02-01')->value('reading');
        $before = $points();

        // Act
        updateHandover($this->handoverId, ['status' => 'cancelled']);

        // Assert
        expect([$before, $points()])->toBe(['25.000000', '10.000000']);
    });

    it('stays cancelled', function () {
        // Arrange
        updateHandover($this->handoverId, ['status' => 'cancelled']);

        // Act & Assert
        expect(fn () => updateHandover($this->handoverId, ['status' => 'active']))->toThrow(QueryException::class, 'cancelled -> active');
    });

    it('is not possible once a reading uses it', function () {
        // Arrange
        TestRecords::meterReading(TestRecords::readingPeriod($this->buildingId), $this->meterId,
            ['meter_assignment_id' => $this->placementId, 'meter_occupancy_assignment_id' => $this->handoverId]);

        // Act & Assert
        expect(fn () => updateHandover($this->handoverId, ['status' => 'cancelled']))
            ->toThrow(QueryException::class, "meter_occupancy_assignments {$this->handoverId} cannot become cancelled");
    });

    it('takes no new reading', function () {
        // Arrange
        updateHandover($this->handoverId, ['status' => 'cancelled']);

        // Act & Assert
        expect(fn () => TestRecords::meterReading(TestRecords::readingPeriod($this->buildingId), $this->meterId,
            ['meter_assignment_id' => $this->placementId, 'meter_occupancy_assignment_id' => $this->handoverId]))
            ->toThrow(QueryException::class, "meter_occupancy_assignments {$this->handoverId} is cancelled");
    });

    it('is ruled for invoices as for readings', function () {
        // Act
        $rules = DB::table('pg_trigger')->whereIn('tgname', ['trg_meter_occupancy_assignments_children_invoices', 'trg_invoices_parent_handover'])->count();

        // Assert
        expect($rules)->toBe(2);
    });
});

describe('declaring that dates lie within a parent', function () {
    it('is not for the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::requireDatesWithinParent('meter_occupancy_assignments', parent: 'meter_assignments',
            foreignKey: 'meter_assignment_id', from: 'valid_from', until: 'valid_to', parentFrom: 'valid_from', parentUntil: 'valid_to', name: 'placement'))
            ->toThrow(QueryException::class, 'permission denied');
    });

    it('refuses an unknown column', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::requireDatesWithinParent('meter_occupancy_assignments', parent: 'meter_assignments',
            foreignKey: 'meter_assignment_id', from: 'valid_from', until: 'valid_to', parentFrom: 'started_on', parentUntil: 'valid_to',
            name: 'placement', connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'Column meter_assignments.started_on does not exist');
    });
});
