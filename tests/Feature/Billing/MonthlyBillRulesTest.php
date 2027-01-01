<?php

/**
 * Phase 8B-1 (design V7.62): a monthly bill agrees with the meter, bills a use
 * once, follows the steps of its cycle and is written only by who collects it.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillingWorld;
use Tests\Support\TestRecords;

/**
 * A flat whose occupant has used a meter since 2026-01-01, read at 20 on the
 * last day of February, in an approved period.
 *
 * @return array{flat: int, placement: int, handover: int, reading: int, period: int}
 */
function readFlat(BillingWorld $world): array
{
    $flatId = TestRecords::flat($world->buildingId);
    $meterId = TestRecords::meter($world->buildingId);
    $placementId = TestRecords::meterAssignment($meterId, $flatId, '2026-01-01');
    $handoverId = TestRecords::meterOccupancyAssignment($placementId, TestRecords::occupancy($flatId, '2026-01-01'), '2026-01-01');
    $periodId = TestRecords::readingPeriod($world->buildingId, 2);
    $readingId = readMeter($periodId, $meterId, $placementId, $handoverId, 0, 20);
    approvePeriod($periodId);

    return ['flat' => $flatId, 'placement' => $placementId, 'handover' => $handoverId, 'reading' => $readingId, 'period' => $periodId];
}

function readMeter(int $periodId, int $meterId, int $placementId, ?int $handoverId, float $from, float $to): int
{
    return TestRecords::approvedMeterReading($periodId, $meterId, [
        'meter_assignment_id' => $placementId, 'meter_occupancy_assignment_id' => $handoverId,
        'previous_reading' => $from, 'current_reading' => $to, 'consumption' => $to - $from, 'reading_taken_at' => '2026-02-28 12:00:00+06',
    ]);
}

function approvePeriod(int $periodId): void
{
    foreach (['collecting', 'review', 'approved'] as $status) {
        DB::table('reading_periods')->where('id', $periodId)->update(['status' => $status]);
    }
}

/**
 * A draft invoice for the flat's 20 m3 of February at 30 BDT, with its gas line.
 *
 * @param  array{flat: int, placement: int, handover: int, reading: int, period: int}  $flat
 * @param  array<string, mixed>  $overrides
 */
function februaryBill(BillingWorld $world, array $flat, array $overrides = [], ?float $lineQuantity = null): int
{
    $mode = $overrides['billing_mode'] ?? 'authorized_meter_billing';
    $cycleId = DB::table('billing_cycles')->where(['building_id' => $world->buildingId, 'billing_mode' => $mode])->value('id')
        ?? TestRecords::billingCycle($flat['period'], ['billing_mode' => $mode]);
    $rateId = DB::table('tariff_versions')->where('building_id', $world->buildingId)->value('id')
        ?? TestRecords::approvedTariffVersion($world->assignmentId, 'GAS');
    $id = TestRecords::invoice($cycleId, [
        'flat_id' => $flat['flat'], 'meter_assignment_id' => $flat['placement'], 'meter_occupancy_assignment_id' => $flat['handover'],
        'meter_reading_id' => $flat['reading'], 'previous_reading' => 0, 'current_reading' => 20, 'consumption' => 20, ...$overrides,
    ]);
    $quantity = $lineQuantity ?? $overrides['consumption'] ?? 20;
    TestRecords::gasChargeLine($id, $rateId, [
        'quantity' => $quantity, 'unit_rate' => 30, 'line_total' => $quantity * 30, 'segment_from' => '2026-02-01', 'segment_to' => '2026-02-28', 'split_method' => 'single_rate',
    ]);

    return $id;
}

function invoiceStatus(int $id): string
{
    return DB::table('invoices')->where('id', $id)->value('status');
}

describe('the use of a month', function () {
    it('is the reading of the meter, with its handover', function () {
        // Arrange
        $world = new BillingWorld;
        $flat = readFlat($world);

        // Act
        $use = DB::selectOne('select * from billable_meter_use(?, ?, ?)', [$world->buildingId, '2026-02-01', '2026-02-28']);

        // Assert
        expect($use)->meter_occupancy_assignment_id->toBe($flat['handover'])->meter_reading_id->toBe($flat['reading'])
            ->last_day->toBe('2026-02-28')->consumption->toBe('20.000000');
    });

    it('is shared between who left, the empty days and who came', function () {
        // Arrange
        $world = new BillingWorld;
        $flatId = TestRecords::flat($world->buildingId);
        $meterId = TestRecords::meter($world->buildingId);
        $placementId = TestRecords::meterAssignment($meterId, $flatId, '2026-02-01');
        $leftId = TestRecords::meterOccupancyAssignment($placementId, TestRecords::occupancy($flatId, '2026-02-01', ['valid_to' => '2026-02-10']), '2026-02-01', ['valid_to' => '2026-02-10', 'closing_reading' => 12]);
        $cameId = TestRecords::meterOccupancyAssignment($placementId, TestRecords::occupancy($flatId, '2026-02-15'), '2026-02-15', ['opening_reading' => 13]);
        $periodId = TestRecords::readingPeriod($world->buildingId, 2);
        readMeter($periodId, $meterId, $placementId, $cameId, 13, 30);
        approvePeriod($periodId);

        // Act
        $uses = DB::table(DB::raw("billable_meter_use({$world->buildingId}, '2026-02-01', '2026-02-28')"))->orderBy('last_day')->get(['meter_occupancy_assignment_id', 'consumption']);

        // Assert
        expect($uses->map(fn ($use) => [$use->meter_occupancy_assignment_id, (float) $use->consumption])->all())
            ->toBe([[$leftId, 12.0], [null, 1.0], [$cameId, 17.0]]);
    });

    it('waits for the approval of the period', function () {
        // Arrange
        $world = new BillingWorld;
        $meterId = TestRecords::meter($world->buildingId);
        readMeter(TestRecords::readingPeriod($world->buildingId, 2), $meterId, TestRecords::meterAssignment($meterId, TestRecords::flat($world->buildingId), '2026-01-01'), null, 0, 20);

        // Act
        $uses = DB::select('select * from billable_meter_use(?, ?, ?)', [$world->buildingId, '2026-02-01', '2026-02-28']);

        // Assert
        expect($uses)->toBe([]);
    });
});

describe('approving an invoice', function () {
    beforeEach(function () {
        $this->world = new BillingWorld;
        $this->flat = readFlat($this->world);
    });

    it('is possible when it bills what the meter shows', function () {
        // Arrange
        $id = februaryBill($this->world, $this->flat);

        // Act
        TestRecords::moveInvoice($id, ['approved']);

        // Assert
        expect(DB::table('invoices')->where('id', $id)->first(['status', 'total']))->toEqual((object) ['status' => 'approved', 'total' => '600.00']);
    });

    it('is refused for another use than the meter shows', function (float $use) {
        // Arrange
        $id = februaryBill($this->world, $this->flat, ['consumption' => $use]);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'the meter shows 20.000000');
    })->with(['more' => [999], 'less' => [5]]);

    it('is refused when its gas lines do not add up to its use', function () {
        // Arrange
        $id = februaryBill($this->world, $this->flat, lineQuantity: 500);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'its gas lines add up to 500');
    });

    it('is refused without a line', function () {
        // Arrange
        $id = TestRecords::invoice(TestRecords::billingCycle($this->flat['period']), ['consumption' => 0]);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'it has no invoice_lines');
    });

    it('is refused for gas without a handover', function () {
        // Arrange
        $id = februaryBill($this->world, $this->flat);
        DB::table('invoices')->where('id', $id)->update(['meter_occupancy_assignment_id' => null]);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'without the handover');
    });

    it('is refused when it does not name the reading the use comes from', function (array $change) {
        // Arrange
        $id = februaryBill($this->world, $this->flat, $change);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'its use comes from reading');
    })->with(['no reading' => [['meter_reading_id' => null]], 'other numbers' => [['previous_reading' => 10, 'current_reading' => 30]]]);

    it('is refused in another unit than the meter counts in', function () {
        // Arrange
        $id = februaryBill($this->world, $this->flat);
        DB::table('invoices')->where('id', $id)->update(['unit_snapshot' => 'kg']);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'counts in kg, its meter does not');
    });

    it('is refused for a use that is billed already', function () {
        // Arrange
        TestRecords::moveInvoice(februaryBill($this->world, $this->flat), ['approved']);
        $id = februaryBill($this->world, $this->flat, ['segment_no' => 2]);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'of which 20.000000 is already billed');
    });

    it('is refused for a use billed in the other stream', function () {
        // Arrange
        TestRecords::moveInvoice(februaryBill($this->world, $this->flat), ['approved']);
        $id = februaryBill($this->world, $this->flat, ['billing_mode' => 'internal_cost_allocation']);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'already billed in the other stream');
    });

    it('is possible again once the wrong invoice is void', function () {
        // Arrange
        $wrongId = februaryBill($this->world, $this->flat);
        TestRecords::moveInvoice($wrongId, ['approved', 'void']);

        // Act
        $id = februaryBill($this->world, $this->flat);
        TestRecords::moveInvoice($id, ['approved']);

        // Assert
        expect([invoiceStatus($wrongId), invoiceStatus($id)])->toBe(['void', 'approved']);
    });

    describe('of a vendor that supplied only some of the days', function () {
        beforeEach(function () {
            DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-10', 'status' => 'ended']);
            $rateId = TestRecords::approvedTariffVersion($this->world->assignmentId, 'GAS');
            $this->share = function (float $use, int $segment) use ($rateId): int {
                $cycleId = DB::table('billing_cycles')->where('building_id', $this->world->buildingId)->value('id') ?? TestRecords::billingCycle($this->flat['period']);
                $id = TestRecords::invoice($cycleId, ['flat_id' => $this->flat['flat'], 'meter_assignment_id' => $this->flat['placement'],
                    'meter_occupancy_assignment_id' => $this->flat['handover'], 'meter_reading_id' => $this->flat['reading'], 'consumption' => $use, 'segment_no' => $segment]);
                TestRecords::gasChargeLine($id, $rateId, ['quantity' => $use, 'unit_rate' => 30, 'line_total' => $use * 30, 'segment_from' => '2026-02-01', 'segment_to' => '2026-02-10']);

                return $id;
            };
        });

        it('is possible for a share of the use', function () {
            // Arrange
            $id = ($this->share)(7, 1);

            // Act
            TestRecords::moveInvoice($id, ['approved']);

            // Assert
            expect(invoiceStatus($id))->toBe('approved');
        });

        it('is refused above what is left', function () {
            // Arrange
            TestRecords::moveInvoice(($this->share)(7, 1), ['approved']);
            $id = ($this->share)(14, 2);

            // Act & Assert
            expect(fn () => TestRecords::moveInvoice($id, ['approved']))->toThrow(QueryException::class, 'of which 7.000000 is already billed');
        });
    });
});

describe('a gas line', function () {
    beforeEach(function () {
        $this->world = new BillingWorld;
        $this->lineId = (int) DB::table('invoice_lines')->where('invoice_id', februaryBill($this->world, readFlat($this->world)))->value('id');
    });

    it('is refused when it is not its quantity at the rate', function (array $change, string $message) {
        // Act & Assert
        expect(fn () => DB::table('invoice_lines')->where('id', $this->lineId)->update($change))->toThrow(QueryException::class, $message);
    })->with([
        'another total' => [['line_total' => 7777], 'ck_invoice_lines_gas_charge_total'],
        'another rate' => [['unit_rate' => 75, 'line_total' => 1500], 'is 30.000000 per m3'],
        'another unit' => [['unit' => 'kg'], 'is 30.000000 per m3'],
        'a negative quantity' => [['quantity' => -20, 'line_total' => -600], 'ck_invoice_lines_gas_charge_total'],
    ]);

    it('bills a day once on an invoice', function () {
        // Arrange
        $line = (array) DB::table('invoice_lines')->where('id', $this->lineId)->first();
        $again = [...array_intersect_key($line, array_flip(['invoice_id', 'line_type', 'description', 'quantity', 'unit', 'unit_rate', 'line_total', 'tariff_version_id', 'split_method'])),
            'segment_from' => '2026-02-28', 'segment_to' => '2026-02-28'];

        // Act & Assert
        expect(fn () => DB::table('invoice_lines')->insert($again))->toThrow(QueryException::class, 'ex_invoice_lines_gas_days_once');
    });
});

describe('the steps', function () {
    beforeEach(function () {
        $this->world = new BillingWorld;
        $this->flat = readFlat($this->world);
        $this->invoiceId = februaryBill($this->world, $this->flat);
        $this->cycleId = (int) DB::table('billing_cycles')->where('building_id', $this->world->buildingId)->value('id');
    });

    it('take no invoice before the cycle calculates', function () {
        // Arrange
        $row = (array) DB::table('invoices')->where('id', $this->invoiceId)->first();
        $row = ['billing_cycle_id' => TestRecords::nextBillingCycle($this->cycleId), 'public_id' => strtolower((string) Str::ulid()), 'invoice_no' => 'EARLY', ...array_diff_key($row, array_flip(['id', 'billing_cycle_id', 'public_id', 'invoice_no']))];

        // Act & Assert
        expect(fn () => DB::table('invoices')->insert($row))->toThrow(QueryException::class, 'is draft: invoices in status draft needs it to be calculating or review');
    });

    it('approve an invoice only in review', function () {
        // Act & Assert
        expect(fn () => DB::table('invoices')->where('id', $this->invoiceId)->update(['status' => 'approved', 'subtotal' => 600, 'total' => 600]))
            ->toThrow(QueryException::class, 'is calculating: invoices in status approved needs it to be review');
    });

    it('issue an invoice only once its cycle is approved', function () {
        // Arrange
        TestRecords::moveInvoice($this->invoiceId, ['approved']);

        // Act & Assert
        expect(fn () => DB::table('invoices')->where('id', $this->invoiceId)->update(['status' => 'issued', 'due_at' => now()]))
            ->toThrow(QueryException::class, 'is review: invoices in status issued needs it to be approved');
    });

    it('approve a cycle only when its invoices are approved or void', function () {
        // Arrange
        TestRecords::moveBillingCycle($this->cycleId, 'review');

        // Act & Assert
        expect(fn () => DB::table('billing_cycles')->where('id', $this->cycleId)->update(['status' => 'approved']))
            ->toThrow(QueryException::class, '1 of its invoices are draft');
    });

    it('finish the issue of a cycle only when every invoice is issued', function () {
        // Arrange
        TestRecords::moveInvoice($this->invoiceId, ['approved']);
        TestRecords::moveBillingCycle($this->cycleId, 'approved');

        // Act & Assert
        expect(fn () => DB::table('billing_cycles')->where('id', $this->cycleId)->update(['status' => 'issued']))
            ->toThrow(QueryException::class, '1 of its invoices are approved');
    });

    it('let an approved cycle go back to review with a reason', function () {
        // Arrange
        TestRecords::moveInvoice($this->invoiceId, ['approved']);
        TestRecords::moveBillingCycle($this->cycleId, 'approved');
        setDatabaseContext(['reason' => 'One flat was billed wrong']);

        // Act
        DB::table('billing_cycles')->where('id', $this->cycleId)->update(['status' => 'review']);

        // Assert
        expect(DB::table('billing_cycles')->where('id', $this->cycleId)->value('status'))->toBe('review');
    });

    it('keep a cycle approved once an invoice is issued', function () {
        // Arrange
        TestRecords::moveInvoice($this->invoiceId, ['approved', 'issued']);
        setDatabaseContext(['reason' => 'Too late']);

        // Act & Assert
        expect(fn () => DB::table('billing_cycles')->where('id', $this->cycleId)->update(['status' => 'review']))
            ->toThrow(QueryException::class, '1 of its invoices are issued');
    });

    it('issue nothing without a day to pay by', function () {
        // Arrange
        TestRecords::moveInvoice($this->invoiceId, ['approved']);
        TestRecords::moveBillingCycle($this->cycleId, 'approved');

        // Act & Assert
        expect(fn () => DB::table('invoices')->where('id', $this->invoiceId)->update(['status' => 'issued']))->toThrow(QueryException::class, 'ck_invoices_issue_days');
    });

    it('stamp when an invoice was issued and a cycle locked', function () {
        // Act
        TestRecords::moveInvoice($this->invoiceId, ['approved', 'issued']);
        TestRecords::moveBillingCycle($this->cycleId, 'locked');

        // Assert
        expect([DB::table('invoices')->where('id', $this->invoiceId)->value('issued_at'), DB::table('billing_cycles')->where('id', $this->cycleId)->value('locked_at')])
            ->each->not->toBeNull();
    });
});

describe('who bills', function () {
    beforeEach(function () {
        $this->world = new BillingWorld;
        $this->flat = readFlat($this->world);
    });

    it('is the gas vendor, from the draft to the issue', function () {
        // Arrange
        $id = februaryBill($this->world, $this->flat);
        $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act
        TestRecords::moveInvoice($id, ['approved', 'issued']);

        // Assert
        expect(invoiceStatus($id))->toBe('issued');
    });

    it('is the owner in its own stream', function () {
        // Arrange
        $id = februaryBill($this->world, $this->flat, ['billing_mode' => 'internal_cost_allocation']);
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act
        TestRecords::moveInvoice($id, ['approved']);

        // Assert
        expect(invoiceStatus($id))->toBe('approved');
    });

    it('never shows a vendor the stream of the owner', function (string $table) {
        // Arrange
        februaryBill($this->world, $this->flat, ['billing_mode' => 'internal_cost_allocation']);
        $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act & Assert
        expect(DB::table($table)->count())->toBe(0);
    })->with(['billing_cycles', 'invoices', 'invoice_lines']);

    it('lets the owner read what the vendor bills', function (string $table) {
        // Arrange
        februaryBill($this->world, $this->flat);
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act & Assert
        expect(DB::table($table)->count())->toBe(1);
    })->with(['billing_cycles', 'invoices', 'invoice_lines']);

    it('refuses the owner a change of what the vendor bills', function (string $table, array $change) {
        // Arrange
        februaryBill($this->world, $this->flat);
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act & Assert
        expect(fn () => DB::table($table)->update($change))->toThrow(QueryException::class, 'row-level security');
    })->with([
        'cycle' => ['billing_cycles', ['due_on' => '2026-04-30']],
        'invoice' => ['invoices', ['customer_name_snapshot' => 'X']],
        'line' => ['invoice_lines', ['description' => 'X']],
    ]);

    it('hides the months before a vendor came', function () {
        // Arrange
        februaryBill($this->world, $this->flat);
        $nextVendorId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $nextVendorId, ['access_role' => 'gas_vendor']);
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-28', 'status' => 'ended']);
        TestRecords::vendorAssignment($this->world->buildingId, '2026-03-01', ['vendor_organization_id' => $nextVendorId]);
        $this->world->writeAs('organization.admin', $nextVendorId);

        // Act & Assert
        expect([DB::table('billing_cycles')->count(), DB::table('invoices')->count()])->toBe([0, 0]);
    });

    it('needs billing.manage', function (string $table, array $change) {
        // Arrange
        februaryBill($this->world, $this->flat);
        $this->world->writeAs('organization.vendor_staff', $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::table($table)->update($change))->toThrow(QueryException::class, 'needs permission billing.manage');
    })->with([
        'cycle' => ['billing_cycles', ['due_on' => '2026-04-30']],
        'invoice' => ['invoices', ['customer_name_snapshot' => 'X']],
        'line' => ['invoice_lines', ['description' => 'X']],
    ]);

    it('needs module.billing in the building', function () {
        // Arrange
        $world = new BillingWorld(['module.gas_supply']);
        februaryBill($world, readFlat($world));
        $world->writeAs('organization.admin', $world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('invoices')->update(['customer_name_snapshot' => 'X']))->toThrow(QueryException::class, 'module.billing');
    });
});
