<?php

/**
 * Gas or vendor changes within a month (Phase 8D-1, design V7.66): who
 * records a change, what is verified, how much a meter used, and the days
 * that are billed already.
 */

use App\Exceptions\Lifecycle\LifecycleViolation;
use App\Services\Lifecycle\LifecycleWrite;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillingWorld;
use Tests\Support\TestRecords;

/** Arranges as gasflow_test again, by nobody. */
function arrangeAgain(): void
{
    DB::statement('RESET ROLE');
    setDatabaseContext(['user_id' => '', 'organization_id' => '']);
}

function moveChange(int $id, string $status): void
{
    LifecycleWrite::withReason(DB::connection(), 'Typed wrong', fn () => DB::table('supply_changes')->where('id', $id)->update(['status' => $status]));
}

beforeEach(function () {
    $this->world = new BillingWorld;
    $this->rateId = $this->world->startBilling();
    $this->main = TestRecords::meter($this->world->buildingId, ['meter_type' => 'main']);
    $this->flat = $this->world->flat('A-1');
    // A change on 15 February: the main meter at 50, the flat's at the given reading.
    $this->changed = function (?float $flatReading = 200, string $day = '2026-02-15', float $mainReading = 50): int {
        $id = TestRecords::supplyChange($this->rateId, $day, ['reason' => 'other']);
        TestRecords::supplyChangeReading($id, $this->main, $mainReading);
        if ($flatReading !== null) {
            TestRecords::supplyChangeReading($id, $this->flat['meter'], $flatReading);
        }

        return $id;
    };
    $this->used = fn (): array => array_map(fn (object $use): array => [$use->previous_reading, $use->current_reading, $use->consumption],
        DB::select('select * from billable_meter_use(?, ?, ?)', [$this->world->buildingId, '2026-02-01', '2026-02-28']));
});

describe('recording a supply change', function () {
    it('is for the building\'s organization with gas_supply.record', function (string $role) {
        // Arrange
        $userId = $this->world->writeAs($role, $this->world->ownerId);

        // Act
        $id = ($this->changed)();

        // Assert
        expect(DB::table('supply_changes')->where('id', $id)->value('recorded_by'))->toBe($userId);
    })->with(['building.manager', 'organization.admin']);

    it('is refused to others of the building\'s organization', function (?string $role) {
        // Arrange
        $this->world->writeAs($role, $this->world->ownerId);

        // Act & Assert
        expect(fn () => TestRecords::supplyChange($this->rateId, '2026-02-15'))->toThrow(QueryException::class, 'needs permission gas_supply.record');
    })->with([['building.caretaker'], [null]]);

    it('is refused to the gas vendor', function () {
        // Arrange
        $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act & Assert
        expect(fn () => TestRecords::supplyChange($this->rateId, '2026-02-15'))->toThrow(QueryException::class, 'row-level security');
    });

    it('needs the permission for its readings too', function () {
        // Arrange
        $id = TestRecords::supplyChange($this->rateId, '2026-02-15');
        $this->world->writeAs('building.caretaker', $this->world->ownerId);

        // Act & Assert
        expect(fn () => TestRecords::supplyChangeReading($id, $this->main, 50))->toThrow(QueryException::class, 'needs permission gas_supply.record');
    });

    it('is not for the future', function () {
        // Arrange
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();

        // Act & Assert
        expect(fn () => TestRecords::supplyChange($this->rateId, $tomorrow))->toThrow(QueryException::class, 'is in the future');
    });

    it('may wait for the rate of the vendor', function () {
        // Act
        $id = TestRecords::supplyChange($this->rateId, '2026-02-15', ['tariff_version_id' => null]);

        // Assert
        expect(DB::table('supply_changes')->where('id', $id)->value('tariff_version_id'))->toBeNull();
    });

    it('names a vendor of the building, also without a rate', function () {
        // Act & Assert
        expect(fn () => TestRecords::supplyChange($this->rateId, '2026-02-15', ['tariff_version_id' => null, 'vendor_organization_id' => $this->world->ownerId]))
            ->toThrow(QueryException::class, 'fk_supply_change_vendor_assignment');
    });
});

describe('verifying a supply change', function () {
    it('stamps who verified it and when', function () {
        // Arrange
        $id = ($this->changed)();
        $userId = $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act
        moveChange($id, 'verified');

        // Assert
        $change = DB::table('supply_changes')->find($id);
        expect($change->verified_by)->toBe($userId)->and($change->verified_at)->not->toBeNull();
    });

    it('refuses a reading below the one before', function () {
        // Arrange
        moveChange(($this->changed)(200, '2026-02-10', 500), 'verified');
        $id = ($this->changed)(200, '2026-02-15', 20);

        // Act & Assert
        expect(fn () => moveChange($id, 'verified'))->toThrow(LifecycleViolation::class, 'does not lie between 500.000000');
    });

    it('refuses a reading above a later one', function () {
        // Arrange
        $this->world->february([[$this->flat, 280]]);
        $id = ($this->changed)(9999);

        // Act & Assert
        expect(fn () => moveChange($id, 'verified'))->toThrow(LifecycleViolation::class, 'and 280.000000');
    });

    it('can be taken back with a reason', function () {
        // Arrange
        $id = ($this->changed)();
        moveChange($id, 'verified');

        // Act
        moveChange($id, 'cancelled');

        // Assert
        expect(DB::table('supply_changes')->where('id', $id)->value('status'))->toBe('cancelled');
    });
});

describe('the use of a meter read at a change', function () {
    it('is counted once, whichever was written first', function (bool $changeFirst) {
        // Arrange
        $write = [fn () => moveChange(($this->changed)(), 'verified'), fn () => $this->world->february([[$this->flat, 280]])];

        // Act
        foreach ($changeFirst ? $write : array_reverse($write) as $step) {
            $step();
        }

        // Assert
        expect(($this->used)())->toBe([['0.000000', '280.000000', '280.000000']]);
    })->with(['the change' => true, 'the reading of the month' => false]);

    it('is not known from the change alone', function () {
        // Arrange
        moveChange(($this->changed)(), 'verified');

        // Act
        $this->world->february([]);

        // Assert
        expect(($this->used)())->toBe([]);
    });

    it('is split between the rates by the reading at the change', function () {
        // Arrange: 2 m3 a day until the change, 20 m3 a day since
        DB::table('tariff_versions')->where('id', $this->rateId)->update(['effective_to' => '2026-02-14']);
        $this->rateId = TestRecords::tariffVersion($this->world->assignmentId, '2026-02-15', ['tariff_code' => 'GAS', 'rate' => 60]);
        DB::table('tariff_versions')->where('id', $this->rateId)->update(['status' => 'approved']);
        moveChange(($this->changed)(90), 'verified');
        $this->world->february([[$this->flat, 370]]);

        // Act
        $split = DB::select("select quantity, split_method from metered_charge_segments(?, 'GAS', null, '2026-02-01', '2026-02-28', 308, 'm3', ?)",
            [$this->world->buildingId, $this->flat['meter']]);

        // Assert
        expect(array_map(fn (object $part): array => (array) $part, $split))
            ->toBe([['quantity' => '28.000000', 'split_method' => 'own_meter'], ['quantity' => '280.000000', 'split_method' => 'own_meter']]);
    });
});

describe('a reading taken through the API after a change', function () {
    beforeEach(function () {
        moveChange(($this->changed)(), 'verified');
        $this->periodId = TestRecords::readingPeriod($this->world->buildingId, 2);
        DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'collecting']);
        $this->world->signIn('organization.admin', $this->world->ownerId);
        $this->submit = fn (int $reading) => test()->postJson("{$this->world->url}/reading-periods/{$this->periodId}/readings", [
            'meter_id' => $this->flat['meter'], 'reading' => $reading, 'taken_at' => '2026-02-28T12:00:00+06:00', 'idempotency_key' => (string) Str::uuid(),
        ]);
    });

    it('counts from the last reading of a period', function () {
        // Act
        $response = ($this->submit)(280);

        // Assert
        $response->assertCreated()->assertJsonPath('data.previous_reading', '0.000000')->assertJsonPath('data.consumption', '280.000000');
    });

    it('is not below the one at the change', function () {
        // Act
        $response = ($this->submit)(150);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reading');
    });
});

describe('days that are billed', function () {
    beforeEach(function () {
        $this->cycle = function (): int {
            $cycleId = TestRecords::billingCycle($this->world->february([[$this->flat, 280]]));
            arrangeAgain();

            return $cycleId;
        };
        $this->url = "{$this->world->url}/vendor-assignments";
        $this->nextVendor = TestRecords::organization(['organization_type' => 'gas_vendor']);
        $this->assignment = fn (string $from): int => TestRecords::vendorAssignment($this->world->buildingId, $from, ['vendor_organization_id' => $this->nextVendor]);
    });

    it('keep their gas', function (string $step) {
        // Arrange
        $id = ($this->changed)();
        if ($step === 'cancelled') {
            moveChange($id, 'verified');
        }
        ($this->cycle)();

        // Act & Assert
        expect(fn () => moveChange($id, $step))->toThrow(LifecycleViolation::class, 'its supply cannot change on 2026-02-15');
    })->with(['verified', 'cancelled']);

    it('take no new change', function () {
        // Arrange
        ($this->cycle)();

        // Act & Assert
        expect(fn () => ($this->changed)())->toThrow(QueryException::class, 'is billed from 2026-02-01 to 2026-02-28');
    });

    it('let go of a change that never counted', function () {
        // Arrange
        $id = ($this->changed)();
        ($this->cycle)();

        // Act
        moveChange($id, 'cancelled');

        // Assert
        expect(DB::table('supply_changes')->where('id', $id)->value('status'))->toBe('cancelled');
    });

    it('may change again once the bills are cancelled', function () {
        // Arrange
        $cycleId = ($this->cycle)();
        LifecycleWrite::withReason(DB::connection(), 'Wrong', fn () => DB::table('billing_cycles')->where('id', $cycleId)->update(['status' => 'cancelled']));

        // Act
        $id = ($this->changed)();

        // Assert
        expect($id)->toBeGreaterThan(0);
    });

    it('keep their vendor', function (array $change) {
        // Arrange
        ($this->cycle)();

        // Act & Assert
        expect(fn () => DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update($change))
            ->toThrow(QueryException::class, 'its vendor cannot change on those days');
    })->with([[['valid_to' => '2026-02-14', 'status' => 'ended']], [['valid_from' => '2026-02-10']]]);

    it('let the vendor end with their last day, and the next one follow', function () {
        // Arrange
        ($this->cycle)();
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-28', 'status' => 'ended']);

        // Act
        $id = ($this->assignment)('2026-03-01');

        // Assert
        expect($id)->toBeGreaterThan(0);
    });

    it('are told when another vendor is assigned over them', function () {
        // Arrange
        ($this->cycle)();
        $vendor = DB::table('organizations')->where('id', $this->nextVendor)->value('public_id');
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $over = test()->postJson($this->url, ['vendor' => $vendor, 'valid_from' => '2026-02-15']);
        $after = test()->postJson($this->url, ['vendor' => $vendor, 'valid_from' => '2026-03-01']);

        // Assert
        $over->assertUnprocessable()->assertJsonValidationErrors(['valid_from' => '2026-02-28']);
        $after->assertCreated();
    });

    it('are told when the vendor is ended within them', function () {
        // Arrange
        ($this->cycle)();
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->world->assignmentId}/status", ['status' => 'ended', 'valid_to' => '2026-02-14']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['valid_to' => '2026-02-28']);
    });
});

describe('a vendor assignment with a supply change', function () {
    it('is not cancelled', function () {
        // Arrange
        ($this->changed)();
        DB::table('tariff_versions')->where('id', $this->rateId)->update(['status' => 'retired']);

        // Act & Assert
        expect(fn () => LifecycleWrite::withReason(DB::connection(), 'Wrong',
            fn () => DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['status' => 'cancelled'])))
            ->toThrow(LifecycleViolation::class, 'supply_changes');
    });
});

describe('the billing cycle of a vendor', function () {
    it('has a vendor when vendors bill', function () {
        // Arrange
        $periodId = $this->world->february([]);

        // Act & Assert
        expect(fn () => TestRecords::billingCycle($periodId, ['vendor_organization_id' => null]))->toThrow(QueryException::class, 'ck_billing_cycles_vendor');
    });

    it('is the only one of that vendor for its days', function () {
        // Arrange
        $periodId = $this->world->february([]);
        TestRecords::billingCycle($periodId);

        // Act & Assert
        expect(fn () => TestRecords::billingCycle($periodId))->toThrow(QueryException::class, 'ex_billing_cycles_no_overlap');
    });

    it('takes no invoice of another vendor', function () {
        // Arrange
        $cycleId = TestRecords::billingCycle($this->world->february([]), ['vendor_organization_id' => TestRecords::organization()]);

        // Act & Assert
        expect(fn () => TestRecords::invoice($cycleId))->toThrow(QueryException::class, 'is in a billing cycle of vendor');
    });
});
