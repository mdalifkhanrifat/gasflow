<?php

/**
 * What a month would bill, before anything is written (Phase 8B-2).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
});

dataset('preview layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** Asks for the preview as the vendor's building manager. */
function previewOf(BillingWorld $world, int $periodId, bool $rowLevelSecurity = true)
{
    $world->signIn('building.manager', $world->vendorId, $rowLevelSecurity);

    return test()->getJson("{$world->url}/reading-periods/{$periodId}/bill-preview");
}

describe('a bill in the preview', function () {
    it('is the use of the meter at the rate, with the names', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->startBilling();
        $periodId = $this->world->february([[$this->world->flat('A-1'), 20]]);

        // Act
        $response = previewOf($this->world, $periodId, $rowLevelSecurity);

        // Assert
        $response->assertOk()->assertExactJson([
            'data' => [
                'blocker' => null, 'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28', 'due_on' => '2026-03-15', 'total' => '600.00',
                'bills' => [[
                    'flat' => 'A-1', 'customer' => 'Occupant of A-1', 'meter_number' => 'M-A-1', 'unit' => 'm3',
                    'previous_reading' => '0.000000', 'current_reading' => '20.000000', 'consumption' => '20.000000', 'total' => '600.00',
                    'lines' => [[
                        'type' => 'gas_charge', 'description' => DB::table('tariff_versions')->where('building_id', $this->world->buildingId)->value('name'),
                        'from' => '2026-02-01', 'to' => '2026-02-28', 'split_method' => 'single_rate',
                        'quantity' => '20.000000', 'unit' => 'm3', 'rate' => '30.000000', 'total' => '600.00',
                    ]],
                ]],
                'unbilled' => [],
            ],
            'meta' => ['cycle_id' => null],
        ]);
    })->with('preview layers');

    it('has a line for each charge', function () {
        // Arrange
        $this->world->startBilling();
        $this->world->charge('METER', 'per_unit', 1.5);
        $this->world->charge('OFFICE', 'percentage', 2.5);
        $this->world->charge('SERVICE', 'fixed_per_invoice', 100);
        $periodId = $this->world->february([[$this->world->flat('A-1'), 20]]);

        // Act
        $bill = previewOf($this->world, $periodId)->json('data.bills.0');

        // Assert
        expect(array_column($bill['lines'], 'total', 'description'))->toMatchArray(['METER' => '30.00', 'OFFICE' => '15.00', 'SERVICE' => '100.00'])
            ->and($bill['total'])->toBe('745.00');
    });

    it('asks who left only for their gas, and who is there on the last day for the monthly charge', function () {
        // Arrange
        $this->world->startBilling();
        $this->world->charge('SERVICE', 'fixed_per_invoice', 100);
        $left = $this->world->flat('A-1', '2026-01-01', '2026-02-10', 12);
        $came = TestRecords::meterOccupancyAssignment($left['placement'], TestRecords::occupancy($left['flat'], '2026-02-11', [
            'customer_id' => TestRecords::customer($this->world->ownerId, ['full_name' => 'Who came']),
        ]), '2026-02-11', ['opening_reading' => 12]);
        $periodId = $this->world->february([[[...$left, 'handover' => $came], 30, 12]]);

        // Act
        $bills = previewOf($this->world, $periodId)->json('data.bills');

        // Assert
        expect(array_map(fn (array $bill): array => [$bill['customer'], $bill['consumption'], $bill['total']], $bills))
            ->toBe([['Occupant of A-1', '12.000000', '360.00'], ['Who came', '18.000000', '640.00']]);
    });

    it('has a line for each rate of the month', function () {
        // Arrange
        $first = $this->world->startBilling();
        DB::table('tariff_versions')->where('id', $first)->update(['effective_to' => '2026-02-14']);
        $second = TestRecords::tariffVersion($this->world->assignmentId, '2026-02-15', ['tariff_code' => 'GAS', 'version_no' => 2, 'rate' => 40]);
        DB::table('tariff_versions')->where('id', $second)->update(['status' => 'approved']);
        $periodId = $this->world->february([[$this->world->flat('A-1'), 20]]);

        // Act
        $lines = previewOf($this->world, $periodId)->json('data.bills.0.lines');

        // Assert
        expect(array_map(fn (array $line): array => [$line['from'], $line['quantity'], $line['rate'], $line['total']], $lines))
            ->toBe([['2026-02-01', '10.000000', '30.000000', '300.00'], ['2026-02-15', '10.000000', '40.000000', '400.00']]);
    });
});

describe('the gas company on a line', function () {
    beforeEach(function () {
        $this->rateId = $this->world->startBilling();
        $mainId = TestRecords::meter($this->world->buildingId, ['meter_type' => 'main']);
        $this->reading = 0;
        $this->gasFrom = function (?string $company, string $day, string $status = 'verified') use ($mainId): void {
            $id = TestRecords::supplyChange($this->rateId, $day, ['reason' => 'supply_exhausted', 'supplier_name' => $company]);
            TestRecords::supplyChangeReading($id, $mainId, $this->reading += 10);
            DB::table('supply_changes')->where('id', $id)->update(['status' => $status]);
        };
        $this->suppliers = function (bool $rowLevelSecurity = true): mixed {
            $line = previewOf($this->world, $this->world->february([[$this->world->flat('A-1'), 20]]), $rowLevelSecurity)->assertOk()->json('data.bills.0.lines.0');

            return $line['suppliers'] ?? null;
        };
    });

    it('is the one named before the month, also after a change that names none', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->gasFrom)('Omera', '2026-01-05');
        ($this->gasFrom)('Bashundhara', '2026-01-20');
        ($this->gasFrom)(null, '2026-01-25');

        // Act
        $suppliers = ($this->suppliers)($rowLevelSecurity);

        // Assert
        expect($suppliers)->toBe([['from' => '2026-02-01', 'name' => 'Bashundhara']]);
    })->with('preview layers');

    it('has each company since its day when the price stays the same', function () {
        // Arrange
        ($this->gasFrom)('Bashundhara', '2026-01-20');
        ($this->gasFrom)('Omera', '2026-02-08');
        ($this->gasFrom)('Omera', '2026-02-12');
        ($this->gasFrom)('Beximco', '2026-02-16');

        // Act
        $suppliers = ($this->suppliers)();

        // Assert
        expect($suppliers)->toBe([['from' => '2026-02-01', 'name' => 'Bashundhara'], ['from' => '2026-02-08', 'name' => 'Omera'], ['from' => '2026-02-16', 'name' => 'Beximco']]);
    });

    it('leaves out a change nobody verified', function () {
        // Arrange
        ($this->gasFrom)('Omera', '2026-02-08', 'recorded');

        // Act
        $suppliers = ($this->suppliers)();

        // Assert
        expect($suppliers)->toBeNull();
    });

    it('stays on the bill that is written', function () {
        // Arrange
        ($this->gasFrom)('Bashundhara', '2026-01-20');
        $periodId = $this->world->february([[$this->world->flat('A-1'), 20]]);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated();

        // Assert
        $bill = $this->getJson("{$this->world->url}/invoices")->assertOk()->json('data.0.id');
        $this->getJson("{$this->world->url}/invoices/{$bill}")->assertOk()->assertJsonPath('data.lines.0.suppliers.0.name', 'Bashundhara');
    });
});

describe('a month supplied by two vendors', function () {
    beforeEach(function () {
        // The first supplies until the 14th at 30, the next from the 15th at 40.
        $this->world->startBilling();
        DB::table('tariff_versions')->where('building_id', $this->world->buildingId)->update(['effective_to' => '2026-02-14']);
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-14', 'status' => 'ended']);
        $this->nextId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $this->nextId, ['access_role' => 'gas_vendor']);
        $assignmentId = TestRecords::vendorAssignment($this->world->buildingId, '2026-02-15', ['vendor_organization_id' => $this->nextId]);
        $rateId = TestRecords::tariffVersion($assignmentId, '2026-02-15', ['tariff_code' => 'GAS', 'rate' => 40]);
        DB::table('tariff_versions')->where('id', $rateId)->update(['status' => 'approved']);
        $this->periodId = $this->world->february([[$this->world->flat('A-1'), 20]]);
    });

    it('bills each vendor\'s own days', function (string $organization, string $total) {
        // Arrange
        $this->world->signIn('organization.admin', $organization === 'first' ? $this->world->vendorId : $this->nextId);

        // Act
        $response = test()->getJson("{$this->world->url}/reading-periods/{$this->periodId}/bill-preview");

        // Assert
        $response->assertOk()->assertJsonPath('data.bills.0.consumption', '10.000000')->assertJsonPath('data.total', $total);
    })->with([['first', '300.00'], ['next', '400.00']]);

    it('lets each bill its part in a cycle of its own, also once the other has issued', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $first = test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $this->periodId])->assertCreated()->json('data.id');
        foreach (['approved', 'issued'] as $status) {
            test()->putJson("{$this->world->url}/billing-cycles/{$first}/status", ['status' => $status])->assertOk();
        }
        $this->world->signIn('organization.admin', $this->nextId);

        // Act
        $second = test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $this->periodId]);
        $approved = test()->putJson("{$this->world->url}/billing-cycles/{$second->json('data.id')}/status", ['status' => 'approved']);

        // Assert
        $second->assertCreated()->assertJson(['data' => ['invoices' => 1, 'total' => '400.00']]);
        $approved->assertOk();
    });

    it('keeps the cycle of one from the other, and shows both to the building', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $first = test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $this->periodId])->assertCreated()->json('data.id');
        $this->world->signIn('organization.admin', $this->nextId, $rowLevelSecurity);

        // Act
        $list = test()->getJson("{$this->world->url}/billing-cycles");
        $preview = test()->getJson("{$this->world->url}/reading-periods/{$this->periodId}/bill-preview");
        $move = test()->putJson("{$this->world->url}/billing-cycles/{$first}/status", ['status' => 'approved']);
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);
        $owners = test()->getJson("{$this->world->url}/billing-cycles");

        // Assert
        $list->assertOk()->assertJsonCount(0, 'data');
        $preview->assertOk()->assertJsonPath('meta.cycle_id', null);
        $move->assertNotFound();
        $owners->assertOk()->assertJsonCount(1, 'data');
    })->with(['row-level security' => true, 'the application alone' => false]);
});

describe('a meter without a bill', function () {
    it('is listed with the reason', function (Closure $arrange, array $expected) {
        // Arrange
        $periodId = $arrange($this->world);

        // Act
        $response = previewOf($this->world, $periodId);

        // Assert
        $response->assertOk()->assertJsonPath('data.bills', [])->assertJsonPath('data.unbilled', [$expected]);
    })->with([
        'an empty flat' => [function (BillingWorld $world): int {
            $world->startBilling();

            return $world->february([[$world->flat('A-1', false), 5]]);
        }, ['meter_number' => 'M-A-1', 'flat' => 'A-1', 'reason' => 'empty_flat', 'consumption' => '5.000000']],
        'an occupant without a handover' => [function (BillingWorld $world): int {
            $world->startBilling();
            $flat = $world->flat('A-1', false);
            TestRecords::occupancy($flat['flat'], '2026-01-01');

            return $world->february([[$flat, 5]]);
        }, ['meter_number' => 'M-A-1', 'flat' => 'A-1', 'reason' => 'not_linked', 'consumption' => '5.000000']],
        'a meter of the building' => [function (BillingWorld $world): int {
            $world->startBilling();
            $meterId = TestRecords::meter($world->buildingId, ['meter_number' => 'MAIN', 'meter_type' => 'main']);

            return $world->february([[['meter' => $meterId, 'placement' => TestRecords::meterAssignment($meterId, null, '2026-01-01'), 'handover' => null], 90]]);
        }, ['meter_number' => 'MAIN', 'flat' => null, 'reason' => 'building_meter', 'consumption' => '90.000000']],
        'a meter that was not read' => [function (BillingWorld $world): int {
            $world->startBilling();
            $world->flat('A-1');

            return $world->february([]);
        }, ['meter_number' => 'M-A-1', 'flat' => 'A-1', 'reason' => 'not_read', 'consumption' => null]],
        'days without a rate' => [function (BillingWorld $world): int {
            TestRecords::billingSetting($world->buildingId);

            return $world->february([[$world->flat('A-1'), 20]]);
        }, ['meter_number' => 'M-A-1', 'flat' => 'A-1', 'reason' => 'no_rate', 'consumption' => '20.000000']],
        'no use and no charge' => [function (BillingWorld $world): int {
            $world->startBilling();

            return $world->february([[$world->flat('A-1'), 0]]);
        }, ['meter_number' => 'M-A-1', 'flat' => 'A-1', 'reason' => 'nothing_used', 'consumption' => '0.000000']],
    ]);
});

describe('a month that cannot be billed', function () {
    it('says what is in the way', function (Closure $arrange, string $blocker) {
        // Arrange
        $periodId = $arrange($this->world);

        // Act
        $response = previewOf($this->world, $periodId);

        // Assert
        $response->assertOk()->assertJsonPath('data.blocker', $blocker)->assertJsonPath('data.bills', []);
    })->with([
        'readings not approved' => [fn (BillingWorld $world) => TestRecords::readingPeriod($world->buildingId, 2), 'period_not_approved'],
        'no schedule' => [fn (BillingWorld $world) => $world->february([]), 'no_schedule'],
        'billing switched off' => [function (BillingWorld $world): int {
            TestRecords::billingSetting($world->buildingId, '2026-01-01', ['frequency' => 'off']);

            return $world->february([]);
        }, 'billing_off'],
        'a schedule with other days' => [function (BillingWorld $world): int {
            TestRecords::billingSetting($world->buildingId, '2026-01-01', ['cycle_start_day' => 10]);

            return $world->february([]);
        }, 'other_days'],
    ]);
});

describe('asking for the preview', function () {
    it('writes nothing', function () {
        // Arrange
        $this->world->startBilling();
        $periodId = $this->world->february([[$this->world->flat('A-1'), 20]]);

        // Act
        previewOf($this->world, $periodId)->assertOk();

        // Assert
        expect(DB::table('billing_cycles')->count() + DB::table('invoices')->count())->toBe(0);
    });

    it('is not found for who may not bill the building', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $periodId = $this->world->february([]);
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->getJson("{$this->world->url}/reading-periods/{$periodId}/bill-preview")->assertNotFound();
    })->with([['organization.vendor_staff', 'vendorId'], ['organization.admin', 'ownerId']])->with('preview layers');
});

describe('the names a vendor bills', function () {
    it('are given only to who bills the building', function (string $role, string $organization, int $names) {
        // Arrange
        $this->world->flat('A-1');
        $this->world->writeAs($role, $this->world->{$organization});

        // Act
        $found = DB::select("select * from billed_customers(?, '2026-02-01', '2026-02-28')", [$this->world->buildingId]);

        // Assert
        expect($found)->toHaveCount($names);
    })->with([
        'the vendor\'s manager' => ['building.manager', 'vendorId', 1],
        'the vendor\'s staff' => ['organization.vendor_staff', 'vendorId', 0],
        'an organization that does not supply it' => ['organization.admin', 'ownerId', 0],
    ]);

    it('are only those of the days it supplied', function () {
        // Arrange
        $this->world->flat('A-1', '2026-01-01', '2026-01-20');
        $this->world->writeAs('building.manager', $this->world->vendorId);

        // Act
        $found = DB::select("select * from billed_customers(?, '2026-02-01', '2026-02-28')", [$this->world->buildingId]);

        // Assert
        expect($found)->toBe([]);
    });
});

describe('a month after one the meter was not read in', function () {
    beforeEach(function () {
        // Used since 1 January; 30 until 14 February, 40 from the 15th.
        $rateId = $this->world->startBilling();
        $this->flat = $this->world->flat('A-1', '2026-01-01');
        TestRecords::backDatedRate($this->world->assignmentId, 40, '2026-02-15', 'GAS');
        $this->change = function (string $day, float $main, ?float $flat) use ($rateId): void {
            $this->main ??= TestRecords::meter($this->world->buildingId, ['meter_type' => 'main', 'installed_at' => '2026-01-01']);
            $id = TestRecords::supplyChange($rateId, $day, ['reason' => 'other', 'tariff_version_id' => null]);
            TestRecords::supplyChangeReading($id, $this->main, $main);
            if ($flat !== null) {
                TestRecords::supplyChangeReading($id, $this->flat['meter'], $flat);
            }
            DB::table('supply_changes')->where('id', $id)->update(['status' => 'verified']);
        };
        $this->quantities = fn (int $periodId): array => array_column(previewOf($this->world, $periodId)->json('data.bills.0.lines'), 'quantity');
    });

    it('gives each rate what its own reading shows', function () {
        // Arrange
        ($this->change)('2026-02-15', 50, 90);

        // Act
        $quantities = ($this->quantities)($this->world->february([[$this->flat, 370]]));

        // Assert: 31 of the 45 days until the change were in January
        expect($quantities)->toBe(['62.000000', '28.000000', '280.000000']);
    });

    it('shares by the main meter since the reading before', function () {
        // Arrange: 50 of 200 m3 in the building until the change
        ($this->change)('2026-02-15', 50, null);
        ($this->change)('2026-03-01', 200, null);

        // Act
        $quantities = ($this->quantities)($this->world->february([[$this->flat, 400]]));

        // Assert: 100 until the change, 31 of its 45 days in January
        expect($quantities)->toBe(['68.888889', '31.111111', '300.000000']);
    });

    it('shares by all days since the reading before', function () {
        // Act
        $quantities = ($this->quantities)($this->world->february([[$this->flat, 590]]));

        // Assert: January, then 14 days at each rate
        expect($quantities)->toBe(['310.000000', '140.000000', '140.000000']);
    });

    it('counts only the month once the one before was read', function () {
        // Arrange
        $this->world->month(1, [[$this->flat, 31]]);

        // Act
        $quantities = ($this->quantities)($this->world->february([[$this->flat, 311, 31]]));

        // Assert
        expect($quantities)->toBe(['140.000000', '140.000000']);
    });
});

describe('a rate that changed in a month the meter was not read in', function () {
    it('prices each day at its own rate', function () {
        // Arrange: 30 until 20 January, then 40; 10 m3 a day
        $this->world->startBilling();
        TestRecords::backDatedRate($this->world->assignmentId, 40, '2026-01-21', 'GAS');
        $periodId = $this->world->february([[$this->world->flat('A-1', '2026-01-01'), 590]]);

        // Act
        $lines = previewOf($this->world, $periodId)->json('data.bills.0.lines');

        // Assert
        expect(array_map(fn (array $line): array => [$line['from'], $line['to'], $line['total']], $lines))->toBe([
            ['2026-01-01', '2026-01-20', '6000.00'], ['2026-01-21', '2026-01-31', '4400.00'], ['2026-02-01', '2026-02-28', '11200.00'],
        ]);
    });

    it('prices the days before the first rate with the first rate', function () {
        // Arrange
        TestRecords::billingSetting($this->world->buildingId);
        TestRecords::backDatedRate($this->world->assignmentId, 30, '2026-02-01', 'GAS');
        $periodId = $this->world->february([[$this->world->flat('A-1', '2026-01-01'), 590]]);

        // Act
        $response = previewOf($this->world, $periodId);

        // Assert
        $response->assertJsonCount(1, 'data.bills.0.lines')->assertJsonPath('data.bills.0.total', '17700.00');
    });
});

describe('a vendor that left in a month the meter was not read in', function () {
    beforeEach(function () {
        // The first supplies until 20 January at 30, the next from the 21st at 40; 10 m3 a day.
        $this->world->startBilling();
        DB::table('tariff_versions')->where('building_id', $this->world->buildingId)->update(['effective_to' => '2026-01-20']);
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-01-20', 'status' => 'ended']);
        $this->nextId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $this->nextId, ['access_role' => 'gas_vendor']);
        $this->nextAssignmentId = TestRecords::vendorAssignment($this->world->buildingId, '2026-01-21', ['vendor_organization_id' => $this->nextId]);
        $rateId = TestRecords::tariffVersion($this->nextAssignmentId, '2026-01-21', ['tariff_code' => 'GAS', 'rate' => 40]);
        DB::table('tariff_versions')->where('id', $rateId)->update(['status' => 'approved']);
        $this->flat = $this->world->flat('A-1', '2026-01-01');
        $this->asVendor = fn (string $vendor, bool $rowLevelSecurity = true) => $this->world->signIn('organization.admin', $vendor === 'first' ? $this->world->vendorId : $this->nextId, $rowLevelSecurity);
    });

    it('bills its own days, and the next one the others', function (string $vendor, string $total, bool $rowLevelSecurity) {
        // Arrange
        $periodId = $this->world->february([[$this->flat, 590]]);
        ($this->asVendor)($vendor, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->world->url}/reading-periods/{$periodId}/bill-preview");

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data.bills')->assertJsonPath('data.bills.0.customer', 'Occupant of A-1')->assertJsonPath('data.total', $total);
    })->with([['first', '6000.00'], ['next', '15600.00']])->with('preview layers');

    it('can issue its bill, and the next one too', function (array $order) {
        // Arrange
        $periodId = $this->world->february([[$this->flat, 590]]);

        // Act
        $moves = [];
        foreach ($order as $vendor) {
            ($this->asVendor)($vendor);
            $cycle = test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->json('data.id');
            foreach (['approved', 'issued'] as $status) {
                $moves[] = test()->putJson("{$this->world->url}/billing-cycles/{$cycle}/status", ['status' => $status])->status();
            }
        }

        // Assert
        expect($moves)->toBe([200, 200, 200, 200]);
    })->with(['the first before the next' => [['first', 'next']], 'the next before the first' => [['next', 'first']]]);

    it('is told nothing about the meters it does not bill', function () {
        // Arrange: B-1 was read in January, C-1 was not read at all
        [$read, $unread] = [$this->world->flat('B-1', '2026-01-01'), $this->world->flat('C-1', '2026-01-01')];
        $this->world->month(1, [[$read, 31]]);
        $periodId = $this->world->february([[$this->flat, 590], [$read, 59, 31]]);
        ($this->asVendor)('first');

        // Act
        $response = test()->getJson("{$this->world->url}/reading-periods/{$periodId}/bill-preview");

        // Assert
        $response->assertJsonCount(1, 'data.bills')->assertJsonCount(0, 'data.unbilled');
    });

    it('bills nothing in the month after when every meter was read', function () {
        // Arrange
        $this->world->month(1, [[$this->flat, 310]]);
        $periodId = $this->world->february([[$this->flat, 590, 310]]);
        ($this->asVendor)('first');

        // Act
        $response = test()->getJson("{$this->world->url}/reading-periods/{$periodId}/bill-preview");

        // Assert
        $response->assertJsonPath('data.blocker', 'not_supplied');
    });

    it('cannot change any more once those days are billed', function () {
        // Arrange
        $periodId = $this->world->february([[$this->flat, 590]]);
        ($this->asVendor)('next');
        test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated();
        DB::statement('RESET ROLE');

        // Act
        $change = fn () => DB::table('building_vendor_assignments')->where('id', $this->nextAssignmentId)->update(['valid_from' => '2026-01-25']);

        // Assert
        expect($change)->toThrow(QueryException::class, 'its vendor cannot change on those days');
    });

    it('has no gas line before the reading the use began with', function () {
        // Arrange: read on 31 January, so February's use is February's only
        $this->world->month(1, [[$this->flat, 310]]);
        $periodId = $this->world->february([[$this->flat, 590, 310]]);
        ($this->asVendor)('next');
        test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated();
        DB::statement('RESET ROLE');

        // Act
        $change = fn () => DB::table('invoice_lines')->where('line_type', 'gas_charge')->update(['segment_from' => '2026-01-31']);

        // Assert
        expect($change)->toThrow(QueryException::class, 'outside the billing cycle');
    });
});
