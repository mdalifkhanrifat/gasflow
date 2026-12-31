<?php

/**
 * Phase 7G-2 (design V7.58): a reconciliation adds up the approved readings
 * of an approved period, is decided once with who and why, and is made again
 * after a rejection.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->buildingId = TestRecords::building();
    [$this->periodId, $this->mainMeterId] = TestRecords::reconcilablePeriod($this->buildingId);
});

/**
 * Reconciles the main meter (100) with the other meters (96) of the period.
 *
 * @param  array<string, mixed>  $overrides
 */
function reconcilePeriod(int $periodId, int $mainMeterId, array $overrides = []): int
{
    return (int) DB::table('meter_reconciliations')->insertGetId([
        'building_id' => DB::table('meters')->where('id', $mainMeterId)->value('building_id'),
        'reading_period_id' => $periodId, 'main_meter_id' => $mainMeterId,
        'main_consumption' => 100, 'submeter_total' => 96, 'variance' => 4,
        ...$overrides,
    ]);
}

/** @param  array<string, mixed>  $change */
function decideReconciliation(int $id, array $change): void
{
    DB::table('meter_reconciliations')->where('id', $id)->update($change);
}

describe('the period of a reconciliation', function () {
    it('is approved first', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId, 11);
        TestRecords::approvedMeterReading($periodId, $this->mainMeterId, ['current_reading' => 100, 'consumption' => 100]);

        // Act & Assert
        expect(fn () => reconcilePeriod($periodId, $this->mainMeterId, ['submeter_total' => 0, 'variance' => 100]))
            ->toThrow(QueryException::class, 'needs it to be approved or locked');
    });

    it('may be locked', function () {
        // Arrange
        DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'locked']);

        // Act
        $id = reconcilePeriod($this->periodId, $this->mainMeterId);

        // Assert
        expect(DB::table('meter_reconciliations')->where('id', $id)->value('status'))->toBe('pending_review');
    });
});

describe('the totals of a reconciliation', function () {
    it('are those of the approved readings', function (array $totals) {
        // Act & Assert
        expect(fn () => reconcilePeriod($this->periodId, $this->mainMeterId, $totals))
            ->toThrow(QueryException::class, 'are not those of the approved readings (100.000000 and 96.000000)');
    })->with([
        'another main total' => [['main_consumption' => 500, 'variance' => 404]],
        'another sub-meter total' => [['submeter_total' => 100, 'variance' => 0]],
    ]);

    it('stay so while it waits for review', function () {
        // Arrange
        $id = reconcilePeriod($this->periodId, $this->mainMeterId);

        // Act & Assert
        expect(fn () => decideReconciliation($id, ['main_consumption' => 96, 'variance' => 0]))
            ->toThrow(QueryException::class, 'are not those of the approved readings');
    });

    it('need a reading of the main meter', function () {
        // Arrange
        $unreadId = TestRecords::meter($this->buildingId, ['meter_type' => 'main']);

        // Act & Assert
        expect(fn () => reconcilePeriod($this->periodId, $unreadId, ['main_consumption' => 0, 'variance' => -96]))
            ->toThrow(QueryException::class, 'has no approved reading in period');
    });

    it('count common area meters, but no rejected reading', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId, 11);
        $commonId = TestRecords::meter($this->buildingId, ['meter_type' => 'common_area']);
        TestRecords::approvedMeterReading($periodId, $this->mainMeterId, ['current_reading' => 100, 'consumption' => 100]);
        TestRecords::approvedMeterReading($periodId, $commonId);
        $rejectedId = TestRecords::meterReading($periodId, TestRecords::meter($this->buildingId));
        DB::table('meter_readings')->where('id', $rejectedId)->update(['status' => 'rejected']);
        foreach (['collecting', 'review', 'approved'] as $status) {
            DB::table('reading_periods')->where('id', $periodId)->update(['status' => $status]);
        }

        // Act
        $id = reconcilePeriod($periodId, $this->mainMeterId, ['submeter_total' => 10, 'variance' => 90]);

        // Assert
        expect((float) DB::table('meter_reconciliations')->where('id', $id)->value('submeter_total'))->toBe(10.0);
    });
});

describe('the decision on a reconciliation', function () {
    it('needs a note unless it is accepted', function (string $status, ?string $note) {
        // Arrange
        $id = reconcilePeriod($this->periodId, $this->mainMeterId);

        // Act & Assert
        expect(fn () => decideReconciliation($id, ['status' => $status, 'resolution_note' => $note]))
            ->toThrow(QueryException::class, 'ck_meter_reconciliations_reason');
    })->with(['adjusted', 'rejected'])->with(['no note' => [null], 'a blank note' => ['  ']]);

    it('names the current user and the time', function (string $status) {
        // Arrange
        $id = reconcilePeriod($this->periodId, $this->mainMeterId);
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act
        decideReconciliation($id, ['status' => $status, 'resolution_note' => 'Leak at the riser']);

        // Assert
        $row = DB::table('meter_reconciliations')->where('id', $id)->first(['reviewed_by', 'reviewed_at']);
        expect($row->reviewed_by)->toBe($userId)->and($row->reviewed_at)->not->toBeNull();
    })->with(['accepted', 'adjusted', 'rejected']);

    it('is made in nobody else\'s name', function () {
        // Arrange
        $id = reconcilePeriod($this->periodId, $this->mainMeterId);
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => TestRecords::user()]);

        // Act & Assert
        expect(fn () => decideReconciliation($id, ['status' => 'accepted', 'reviewed_by' => $otherId]))
            ->toThrow(QueryException::class, 'reviewed_by must be the current user');
    });

    it('leaves room for a new one only after a rejection', function () {
        // Arrange
        decideReconciliation(reconcilePeriod($this->periodId, $this->mainMeterId), ['status' => 'rejected', 'resolution_note' => 'Try again']);

        // Act
        $id = reconcilePeriod($this->periodId, $this->mainMeterId);
        decideReconciliation($id, ['status' => 'accepted']);

        // Assert
        expect(fn () => reconcilePeriod($this->periodId, $this->mainMeterId))
            ->toThrow(QueryException::class, 'uq_meter_reconciliation_period');
    });
});
