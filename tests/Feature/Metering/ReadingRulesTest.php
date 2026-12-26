<?php

/**
 * Phase 7E-1 (design V7.56): the values of a reading, what stays once it is
 * decided, who did it, and when its period may be approved or cancelled.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * Moves the reading to the status, with a revision when it is superseded.
 */
function decideReading(int $readingId, string $status): void
{
    if ($status === 'superseded') {
        decideReading($readingId, 'approved');
        DB::table('meter_reading_revisions')->insert(readingRevisionRow($readingId));
    }
    DB::table('meter_readings')->where('id', $readingId)->update(['status' => $status]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function readingRevisionRow(int $readingId, array $overrides = []): array
{
    return [
        'meter_reading_id' => $readingId, 'revision_no' => 1, 'previous_reading' => 0, 'current_reading' => 12, 'consumption' => 12,
        'reason' => 'Photo shows 12, not 10', 'submitted_by' => TestRecords::user(), ...$overrides,
    ];
}

beforeEach(function () {
    $this->buildingId = TestRecords::building();
    $this->periodId = TestRecords::readingPeriod($this->buildingId, 2);
    $this->meterId = TestRecords::meter($this->buildingId, ['meter_factor' => 2, 'rollover_max' => 9999]);
    $this->read = fn (array $overrides = [], ?int $meterId = null): int => TestRecords::meterReading($this->periodId, $meterId ?? $this->meterId, [
        'previous_reading' => 10, 'current_reading' => 30, 'meter_factor_snapshot' => 2, 'consumption' => 40,
        'reading_taken_at' => '2026-02-28 18:00:00+06', ...$overrides,
    ]);
});

describe('the consumption of a reading', function () {
    it('is what the meter measured', function (array $row) {
        // Act
        $id = ($this->read)($row);

        // Assert
        expect(DB::table('meter_readings')->where('id', $id)->exists())->toBeTrue();
    })->with([
        'the difference by the factor' => [[]],
        'nothing used' => [['current_reading' => 10, 'consumption' => 0]],
        'started again at 0' => [['previous_reading' => 9990, 'current_reading' => 5, 'consumption' => 28]],
    ]);

    it('is refused when it does not follow from the readings', function (array $row, string $message) {
        // Act & Assert
        expect(fn () => ($this->read)($row))->toThrow(QueryException::class, $message);
    })->with([
        'another number' => [['consumption' => 999], 'does not follow from'],
        'without the factor' => [['consumption' => 20], 'does not follow from'],
        'another factor' => [['meter_factor_snapshot' => 7, 'consumption' => 140], 'is not that of meter'],
        'above the highest reading' => [['previous_reading' => 10000, 'current_reading' => 5, 'consumption' => 0], 'is below the previous'],
    ]);

    it('is refused below the previous reading of a meter that never starts again', function () {
        // Arrange
        $meterId = TestRecords::meter($this->buildingId, ['meter_factor' => 2]);

        // Act & Assert
        expect(fn () => ($this->read)(['current_reading' => 5, 'consumption' => 0], $meterId))
            ->toThrow(QueryException::class, 'does not start again at 0');
    });

    it('is checked when the numbers are corrected', function () {
        // Arrange
        $id = ($this->read)();

        // Act & Assert
        expect(fn () => DB::table('meter_readings')->where('id', $id)->update(['current_reading' => 31]))
            ->toThrow(QueryException::class, 'does not follow from');
    });
});

describe('the day and meter of a reading', function () {
    it('lies between the start of its period and today, in the building', function (string $takenAt, bool $accepted) {
        // Act
        $write = fn () => ($this->read)(['reading_taken_at' => $takenAt]);

        // Assert
        $accepted
            ? expect($write())->toBeInt()
            : expect($write)->toThrow(QueryException::class, 'does not belong to the period');
    })->with([
        'its first day in Dhaka, still January in UTC' => ['2026-01-31 18:30:00+00', true],
        'some days after it ended' => ['2026-03-03 10:00:00+06', true],
        'the day before' => ['2026-01-31 23:59:00+06', false],
        'the future' => ['2099-02-28 10:00:00+06', false],
    ]);

    it('names the placement of that day', function (string $given, bool $accepted) {
        // Arrange
        $placements = [
            'earlier' => TestRecords::meterAssignment($this->meterId, TestRecords::flat($this->buildingId), '2026-01-01', ['valid_to' => '2026-02-10']),
            'current' => TestRecords::meterAssignment($this->meterId, TestRecords::flat($this->buildingId), '2026-02-11'),
            'none' => null,
        ];

        // Act
        $write = fn () => ($this->read)(['meter_assignment_id' => $placements[$given]]);

        // Assert
        $accepted
            ? expect($write())->toBeInt()
            : expect($write)->toThrow(QueryException::class, "has placement {$placements['current']} on 2026-02-28");
    })->with([['current', true], ['earlier', false], ['none', false]]);

    it('is not a deleted meter', function () {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update(['is_deleted' => true]);

        // Act & Assert
        expect(fn () => ($this->read)())->toThrow(QueryException::class, 'deleted');
    });

    it('is not a meter that left', function (string $status) {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update(['status' => $status]);

        // Act & Assert
        expect(fn () => ($this->read)())->toThrow(QueryException::class, "meters {$this->meterId} is {$status}");
    })->with(['removed', 'replaced']);
});

describe('a decided reading', function () {
    it('leaves room for a new one when it no longer counts', function (string $status) {
        // Arrange
        decideReading(($this->read)(), $status);

        // Act
        $id = ($this->read)();

        // Assert
        expect(DB::table('meter_readings')->where('id', $id)->value('status'))->toBe('submitted');
    })->with(['rejected', 'superseded']);

    it('leaves room for a new one of the same occupancy', function () {
        // Arrange
        $flatId = TestRecords::flat($this->buildingId);
        $placementId = TestRecords::meterAssignment($this->meterId, $flatId, '2026-01-01');
        $billed = [
            'meter_assignment_id' => $placementId,
            'meter_occupancy_assignment_id' => TestRecords::meterOccupancyAssignment($placementId, TestRecords::occupancy($flatId, '2026-01-01'), '2026-01-01'),
        ];
        decideReading(($this->read)($billed), 'rejected');

        // Act
        $id = ($this->read)($billed);

        // Assert
        expect(DB::table('meter_readings')->where('id', $id)->value('status'))->toBe('submitted');
    });

    it('keeps its numbers once approved', function () {
        // Arrange
        $id = ($this->read)();
        decideReading($id, 'approved');

        // Act & Assert
        expect(fn () => DB::table('meter_readings')->where('id', $id)->update(['current_reading' => 31, 'consumption' => 42]))
            ->toThrow(QueryException::class, 'current_reading, consumption can no longer change');
    });

    it('is not superseded without a revision', function () {
        // Arrange
        $id = ($this->read)();
        decideReading($id, 'approved');

        // Act & Assert
        expect(fn () => DB::table('meter_readings')->where('id', $id)->update(['status' => 'superseded']))
            ->toThrow(QueryException::class, 'it has no meter_reading_revisions');
    });
});

describe('revisions and decisions', function () {
    it('are only made of an approved reading', function () {
        // Arrange
        $id = ($this->read)();

        // Act & Assert
        expect(fn () => DB::table('meter_reading_revisions')->insert(readingRevisionRow($id)))
            ->toThrow(QueryException::class, "meter_readings {$id} is submitted");
    });

    it('need a reason', function (string $table, array $row, string $constraint) {
        // Arrange
        $id = ($this->read)();
        decideReading($id, 'approved');
        $defaults = $table === 'reading_approvals'
            ? ['meter_reading_id' => $id, 'reviewer_user_id' => TestRecords::user()]
            : readingRevisionRow($id);

        // Act & Assert
        expect(fn () => DB::table($table)->insert([...$defaults, ...$row]))->toThrow(QueryException::class, $constraint);
    })->with([
        'a refusal' => ['reading_approvals', ['decision' => 'rejected'], 'ck_reading_approvals_reason'],
        'a correction' => ['reading_approvals', ['decision' => 'correction_requested', 'reason' => '  '], 'ck_reading_approvals_reason'],
        'a revision' => ['meter_reading_revisions', ['reason' => ' '], 'ck_meter_reading_revisions_reason'],
    ]);

    it('are written once', function (string $table, array $change) {
        // Arrange
        $readingId = ($this->read)();
        decideReading($readingId, 'approved');
        $id = DB::table($table)->insertGetId($table === 'reading_approvals'
            ? ['meter_reading_id' => $readingId, 'reviewer_user_id' => TestRecords::user(), 'decision' => 'approved']
            : readingRevisionRow($readingId));

        // Act & Assert
        expect(fn () => DB::table($table)->where('id', $id)->update($change))
            ->toThrow(QueryException::class, array_key_first($change).' can no longer change');
    })->with([
        'a decision' => ['reading_approvals', ['decision' => 'rejected']],
        'a revision' => ['meter_reading_revisions', ['current_reading' => 1]],
    ]);
});

describe('who did it', function () {
    beforeEach(function () {
        $this->userId = TestRecords::user();
        $this->otherId = TestRecords::user();
    });

    it('is the current user', function (string $table, string $column, Closure $row) {
        // Arrange
        $row = $row->call($this);
        setDatabaseContext(['user_id' => $this->userId]);

        // Act
        $id = DB::table($table)->insertGetId([...$row, $column => null]);

        // Assert
        expect(DB::table($table)->where('id', $id)->value($column))->toBe($this->userId)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, $column => $this->otherId])))
            ->toThrow(QueryException::class, "{$column} must be the current user");
    })->with([
        'a reading' => ['meter_readings', 'submitted_by', fn () => [
            'reading_period_id' => $this->periodId, 'building_id' => $this->buildingId, 'meter_id' => $this->meterId, 'previous_reading' => 10,
            'current_reading' => 30, 'meter_factor_snapshot' => 2, 'consumption' => 40, 'reading_taken_at' => '2026-02-28 18:00:00+06',
            'idempotency_key' => '01990000-0000-7000-8000-000000000001',
        ]],
        'a decision' => ['reading_approvals', 'reviewer_user_id', fn () => ['meter_reading_id' => ($this->read)(), 'decision' => 'approved']],
        'a period' => ['reading_periods', 'opened_by', fn () => [
            'building_id' => $this->buildingId, 'period_year' => 2026, 'period_month' => 3, 'starts_on' => '2026-03-01', 'ends_on' => '2026-03-31',
        ]],
    ]);

    it('is the one who submits a corrected reading', function () {
        // Arrange
        $id = ($this->read)(['submitted_by' => $this->otherId]);
        decideReading($id, 'correction_requested');
        setDatabaseContext(['user_id' => $this->userId]);

        // Act
        DB::table('meter_readings')->where('id', $id)->update(['status' => 'submitted', 'submitted_by' => $this->userId]);

        // Assert
        expect(DB::table('meter_readings')->where('id', $id)->value('submitted_by'))->toBe($this->userId);
    });

    it('stays while a submitted reading waits', function () {
        // Arrange
        $id = ($this->read)();

        // Act & Assert
        expect(fn () => DB::table('meter_readings')->where('id', $id)->update(['submitted_by' => $this->otherId]))
            ->toThrow(QueryException::class, 'submitted_by can no longer change');
    });
});

describe('a reading period', function () {
    it('is approved once every reading is decided', function (string $status, bool $accepted) {
        // Arrange
        $id = ($this->read)();
        if ($status !== 'submitted') {
            decideReading($id, $status);
        }
        foreach (['collecting', 'review'] as $step) {
            DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => $step]);
        }

        // Act
        $approve = fn () => DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'approved']);

        // Assert
        $accepted
            ? expect($approve())->toBe(1)
            : expect($approve)->toThrow(QueryException::class, "reading_periods {$this->periodId} cannot become approved");
    })->with([['approved', true], ['rejected', true], ['superseded', true], ['submitted', false], ['correction_requested', false]]);

    it('is not cancelled with a live reading', function (string $status, bool $accepted) {
        // Arrange
        decideReading(($this->read)(), $status);

        // Act
        $cancel = fn () => DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'cancelled']);

        // Assert
        $accepted
            ? expect($cancel())->toBe(1)
            : expect($cancel)->toThrow(QueryException::class, "reading_periods {$this->periodId} cannot become cancelled");
    })->with([['rejected', true], ['superseded', true], ['approved', false]]);

    it('is stamped when it is locked, not before', function () {
        // Arrange
        $id = TestRecords::approvedReadingPeriod($this->buildingId, 3);

        // Act & Assert
        expect(fn () => DB::transaction(fn () => DB::table('reading_periods')->where('id', $id)->update(['locked_at' => '2020-01-01'])))
            ->toThrow(QueryException::class, 'ck_reading_periods_locked_at');
        DB::table('reading_periods')->where('id', $id)->update(['status' => 'locked']);
        expect(DB::table('reading_periods')->where('id', $id)->value('locked_at'))->not->toBeNull();
    });
});
