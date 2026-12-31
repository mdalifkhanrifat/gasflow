<?php

/**
 * What was used before a tenant or meter changed within a period (Phase
 * 7J-1, design V7.60): it is in no reading of the period, and the
 * reconciliation counts it. The period is October 2026, in which the main
 * meter used 100 and one other meter 96.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['timezone' => 'Asia/Dhaka']);
    $this->mainId = placedMainMeter($this->buildingId, 'MAIN-1');
    $this->periodId = TestRecords::readingPeriod($this->buildingId, 10);
    TestRecords::approvedMeterReading($this->periodId, $this->mainId, ['current_reading' => 100, 'consumption' => 100]);
    TestRecords::approvedMeterReading($this->periodId, null, ['current_reading' => 96, 'consumption' => 96]);
    $this->url = reconciliationUrl($this->buildingId, $this->periodId);
});

/**
 * A meter of a new flat, placed from the given day.
 *
 * @param  array<string, mixed>  $placement
 * @param  array<string, mixed>  $meter
 * @return array{int, int, int} the meter, its placement and the flat
 */
function changedMeter(string $number, string $from = '2026-10-01', array $placement = [], array $meter = []): array
{
    $meterId = TestRecords::meter(test()->buildingId, ['meter_number' => $number, ...$meter]);
    $flatId = TestRecords::flat(test()->buildingId, ['code' => "F-{$number}"]);

    return [$meterId, TestRecords::meterAssignment($meterId, $flatId, $from, ['opening_reading' => 0, ...$placement]), $flatId];
}

/** A tenant billed for the placement over those days. */
function tenantOfMeter(int $placementId, int $flatId, string $from, ?string $to, float $opening, ?float $closing): int
{
    $occupancyId = TestRecords::occupancy($flatId, $from, ['valid_to' => $to]);

    return TestRecords::meterOccupancyAssignment($placementId, $occupancyId, $from, ['valid_to' => $to, 'opening_reading' => $opening, 'closing_reading' => $closing]);
}

/** Approves the period: from then on its readings do not change. */
function approveReadPeriod(): void
{
    foreach (['collecting', 'review', 'approved'] as $status) {
        DB::table('reading_periods')->where('id', test()->periodId)->update(['status' => $status]);
    }
}

/**
 * The reconciliation page of the period, approved now.
 *
 * @return array<string, mixed>
 */
function balanceOf(string $url, bool $rowLevelSecurity = true): array
{
    approveReadPeriod();
    reconcileAs('organization.admin', test()->organizationId, rowLevelSecurity: $rowLevelSecurity);

    return test()->getJson($url)->assertOk()->json('data');
}

describe('a period in which the tenant changed', function () {
    it('counts what the one who left used', function (bool $rowLevelSecurity) {
        // Arrange
        [$meterId, $placementId, $flatId] = changedMeter('M-2');
        tenantOfMeter($placementId, $flatId, '2026-10-01', '2026-10-15', 0, 15);
        tenantOfMeter($placementId, $flatId, '2026-10-16', null, 15, null);
        TestRecords::approvedMeterReading($this->periodId, $meterId, ['previous_reading' => 15, 'current_reading' => 25, 'consumption' => 10]);

        // Act
        $balance = balanceOf($this->url, $rowLevelSecurity);

        // Assert
        expect($balance['submeter_total'])->toBe('121.000000')->and($balance['unread_use'])->toBe(['total' => 1, 'meters' => [
            ['meter_number' => 'M-2', 'flat' => 'F-M-2', 'last_day' => '2026-10-15', 'consumption' => '15.000000'],
        ]]);
    })->with(['under row-level security' => [true], 'by the application alone' => [false]]);

    it('counts what was used while the flat was empty', function () {
        // Arrange
        [, $placementId, $flatId] = changedMeter('M-2');
        tenantOfMeter($placementId, $flatId, '2026-10-01', '2026-10-10', 0, 10);
        tenantOfMeter($placementId, $flatId, '2026-10-20', null, 13, null);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect(array_column($balance['unread_use']['meters'], 'consumption', 'last_day'))->toBe(['2026-10-10' => '10.000000', '2026-10-19' => '3.000000']);
    });

    it('starts from the reading of the period before', function () {
        // Arrange
        [$meterId, $placementId, $flatId] = changedMeter('M-2', '2026-09-01');
        tenantOfMeter($placementId, $flatId, '2026-09-01', '2026-10-15', 0, 75);
        TestRecords::approvedMeterReading(TestRecords::readingPeriod($this->buildingId, 9), $meterId,
            ['current_reading' => 60, 'consumption' => 60, 'reading_taken_at' => '2026-09-30 12:00:00+06']);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect($balance['submeter_total'])->toBe('111.000000');
    });

    it('leaves a change after its last day to the next one', function () {
        // Arrange
        [, $placementId, $flatId] = changedMeter('M-2');
        tenantOfMeter($placementId, $flatId, '2026-10-01', '2026-11-05', 0, 15);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect([$balance['submeter_total'], $balance['unread_use']['total']])->toBe(['96.000000', 0]);
    });
});

describe('a period in which a meter was taken out', function () {
    it('counts what it measured until then', function () {
        // Arrange
        changedMeter('M-2', placement: ['valid_to' => '2026-10-15', 'closing_reading' => 20]);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect([$balance['submeter_total'], $balance['ended']['total']])->toBe(['116.000000', 0]);
    });

    it('counts it for the main meter too', function () {
        // Arrange
        $oldMainId = TestRecords::meter($this->buildingId, ['meter_number' => 'MAIN-0', 'meter_type' => 'main']);
        TestRecords::meterAssignment($oldMainId, null, '2026-10-01', ['opening_reading' => 0, 'valid_to' => '2026-10-10', 'closing_reading' => 30]);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect([$balance['main_consumption'], $balance['submeter_total']])->toBe(['130.000000', '96.000000']);
    });

    it('knows a meter that started again at 0', function () {
        // Arrange
        changedMeter('M-2', placement: ['opening_reading' => 990, 'valid_to' => '2026-10-15', 'closing_reading' => 4], meter: ['initial_reading' => 990, 'rollover_max' => 1000]);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect($balance['unread_use']['meters'][0]['consumption'])->toBe(DB::scalar('select round(meter_consumption(990, 4, 1, 1000), 6)'));
    });

    it('does not count a last day that was read', function () {
        // Arrange
        [$meterId] = changedMeter('M-2', placement: ['valid_to' => '2026-10-31', 'closing_reading' => 10]);
        TestRecords::approvedMeterReading($this->periodId, $meterId, ['current_reading' => 10, 'consumption' => 10, 'reading_taken_at' => '2026-10-31 12:00:00+06']);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect([$balance['submeter_total'], $balance['unread_use']['total']])->toBe(['106.000000', 0]);
    });

    it('names one without a closing reading, whose use nobody knows', function () {
        // Arrange
        changedMeter('M-2', placement: ['valid_to' => '2026-10-15']);

        // Act
        $balance = balanceOf($this->url);

        // Assert
        expect([$balance['submeter_total'], $balance['unread_use']['total'], $balance['ended']['meters'][0]['meter_number']])->toBe(['96.000000', 0, 'M-2']);
    });
});

describe('a reconciliation of such a period', function () {
    beforeEach(function () {
        [, $this->placementId, $this->flatId] = changedMeter('M-2');
        $this->handoverId = tenantOfMeter($this->placementId, $this->flatId, '2026-10-01', '2026-10-15', 0, 4);
        approveReadPeriod();
    });

    it('holds the whole use', function () {
        // Arrange
        reconcileAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url);

        // Assert
        $response->assertCreated()->assertJsonPath('data.submeter_total', '100.000000')->assertJsonPath('data.variance', '0.000000');
    });

    it('is refused by the database without it', function () {
        // Act & Assert
        expect(fn () => reconcilePeriod($this->periodId, $this->mainId))->toThrow(QueryException::class, '(100.000000 and 100.000000)');
    });

    it('keeps its numbers when the change is cancelled afterwards', function () {
        // Arrange
        reconcileAs('organization.admin', $this->organizationId);
        test()->postJson($this->url)->assertCreated();
        DB::statement('RESET ROLE');
        DB::table('meter_occupancy_assignments')->where('id', $this->handoverId)->update(['status' => 'cancelled']);
        useAppRole();

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertJsonPath('data.submeter_total', '100.000000')->assertJsonPath('data.unread_use.total', 0);
    });
});
