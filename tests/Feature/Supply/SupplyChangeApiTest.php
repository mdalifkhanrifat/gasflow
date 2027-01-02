<?php

/**
 * Other gas in a building from a day on (Phase 8D-2, design V7.66): recorded
 * by the building's own organization, with another vendor or without, then
 * verified or cancelled by its admin. Under row-level security and by the
 * application alone.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->rateId = $this->world->startBilling();
    $this->main = TestRecords::meter($this->world->buildingId, ['meter_type' => 'main', 'meter_number' => 'MAIN']);
    $this->flat = $this->world->flat('A-1');
    $this->nextId = TestRecords::organization(['organization_type' => 'gas_vendor', 'name' => 'Next Gas']);
    $this->next = DB::table('organizations')->where('id', $this->nextId)->value('public_id');
    $this->url = "{$this->world->url}/supply-changes";
});

dataset('supply change layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Sent by the signed-in user: other gas from 15 February, the main meter at 50.
 *
 * @param  array<string, mixed>  $details
 */
function recordChange(array $details = []): TestResponse
{
    return test()->postJson(test()->url, [
        'effective_on' => '2026-02-15', 'reason' => 'supply_exhausted',
        'readings' => [['meter_id' => test()->main, 'reading' => 50]], ...$details,
    ]);
}

/** The id of a change recorded by the owner's admin, who stays signed in. */
function recordedChange(array $details = []): int
{
    test()->world->signIn('organization.admin', test()->world->ownerId);

    return recordChange($details)->assertCreated()->json('data.id');
}

/** As gasflow_test again, by nobody. */
function behindTheApi(): void
{
    DB::statement('RESET ROLE');
    setDatabaseContext(['user_id' => '', 'organization_id' => '']);
}

describe('recording a change', function () {
    it('keeps the day, the vendor and the readings', function (string $role, bool $rowLevelSecurity) {
        // Arrange
        $user = $this->world->signIn($role, $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = recordChange(['notes' => 'Ran dry', 'readings' => [['meter_id' => $this->main, 'reading' => '50.5'], ['meter_id' => $this->flat['meter'], 'reading' => 20]]]);

        // Assert
        $response->assertCreated()->assertJson(['data' => [
            'effective_on' => '2026-02-15', 'reason' => 'supply_exhausted', 'status' => 'recorded', 'notes' => 'Ran dry',
            'recorded_by' => ['id' => $user->public_id], 'verified_by' => null,
            'readings' => [
                ['meter_id' => $this->main, 'meter_number' => 'MAIN', 'meter_type' => 'main', 'reading' => '50.500000'],
                ['meter_id' => $this->flat['meter'], 'meter_number' => 'M-A-1', 'reading' => '20.000000'],
            ],
        ]]);
    })->with(['building.manager', 'organization.admin'])->with('supply change layers');

    it('keeps the gas company and offers it the next time', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->ownerId);

        // Act
        $response = recordChange(['supplier_name' => 'Bashundhara']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.supplier_name', 'Bashundhara');
        $this->getJson($this->url)->assertOk()->assertJsonPath('meta.suppliers', ['Bashundhara']);
    });

    it('needs no gas company', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->ownerId);

        // Act
        $response = recordChange(['supplier_name' => '']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.supplier_name', null);
    });

    it('names the rate of that day', function () {
        // Act
        $id = recordedChange();

        // Assert
        behindTheApi();
        expect(DB::table('supply_changes')->where('id', $id)->value('tariff_version_id'))->toBe($this->rateId);
    });

    it('can be done the day before', function () {
        // Arrange: the clock of the application a little ahead of the database
        $this->world->signIn('organization.admin', $this->world->ownerId);
        $this->travel(5)->seconds();

        // Act
        $response = recordChange(['effective_on' => now('Asia/Dhaka')->addDay()->toDateString()]);

        // Assert
        $response->assertCreated();
    });

    it('is not for others', function (string $role, string $side) {
        // Arrange
        $this->world->signIn($role, $side === 'owner' ? $this->world->ownerId : $this->world->vendorId);

        // Act
        $response = recordChange();

        // Assert
        $response->assertNotFound();
    })->with([['building.caretaker', 'owner'], ['organization.admin', 'vendor']]);

    it('refuses what does not fit, on its field', function (Closure $details, string $field) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = recordChange($details());

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'no main meter' => [fn () => ['readings' => [['meter_id' => test()->flat['meter'], 'reading' => 5]]], 'readings'],
        'no readings' => [fn () => ['readings' => []], 'readings'],
        'a meter of another building' => [fn () => ['readings' => [['meter_id' => 999999, 'reading' => 5]]], 'readings.0.meter_id'],
        'the day after tomorrow' => [fn () => ['effective_on' => now('Asia/Dhaka')->addDays(2)->toDateString()], 'effective_on'],
        'a day without a vendor' => [fn () => ['effective_on' => '2025-12-01'], 'effective_on'],
        'an unknown vendor' => [fn () => ['vendor' => 'nobody'], 'vendor'],
        'an unknown reason' => [fn () => ['reason' => 'bored'], 'reason'],
    ]);

    it('refuses a reading above the next one known', function () {
        // Arrange
        $this->world->february([[$this->flat, 280]]);
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = recordChange(['readings' => [['meter_id' => $this->main, 'reading' => 50], ['meter_id' => $this->flat['meter'], 'reading' => 281]]]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['readings.1.reading' => '280']);
    });

    it('refuses a second change of the day', function () {
        // Arrange
        recordedChange();

        // Act
        $response = recordChange();

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['effective_on' => __('supply.change_exists')]);
    });

    it('refuses a day that is billed', function () {
        // Arrange
        TestRecords::billingCycle($this->world->february([[$this->flat, 280]]));
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = recordChange();

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['effective_on' => '2026-02-28']);
    });
});

describe('a change with another vendor', function () {
    it('assigns the vendor and lets it set its rate', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = recordChange(['vendor' => $this->next, 'reason' => 'vendor_changed', 'agreement_reference' => 'AG-7']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.vendor', ['public_id' => $this->next, 'name' => 'Next Gas']);
        $this->world->signIn('organization.admin', $this->nextId, $rowLevelSecurity);
        $this->postJson("{$this->world->url}/tariffs", ['name' => 'Next', 'unit' => 'm3', 'rate' => 40, 'effective_from' => '2026-02-15'])->assertCreated();
        behindTheApi();
        expect(DB::table('building_vendor_assignments')->where('building_id', $this->world->buildingId)->orderBy('id')->get(['valid_from', 'valid_to', 'status', 'agreement_reference'])->map(fn ($a) => array_values((array) $a))->all())
            ->toBe([['2026-01-01', '2026-02-14', 'ended', null], ['2026-02-15', null, 'active', 'AG-7']]);
    })->with('supply change layers');

    it('keeps the access the vendor has', function () {
        // Arrange
        TestRecords::accessGrant($this->world->buildingId, $this->nextId, ['access_role' => 'gas_vendor']);

        // Act
        recordedChange(['vendor' => $this->next]);

        // Assert
        behindTheApi();
        expect(DB::table('building_access_grants')->where('grantee_organization_id', $this->nextId)->count())->toBe(1);
    });

    it('is only for who may change the vendor', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->ownerId);

        // Act
        $response = recordChange(['vendor' => $this->next]);

        // Assert
        $response->assertForbidden();
    });

    it('changes nothing when a reading is refused', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = recordChange(['vendor' => $this->next, 'readings' => [['meter_id' => 999999, 'reading' => 1]]]);

        // Assert
        $response->assertUnprocessable();
        behindTheApi();
        expect(DB::table('building_vendor_assignments')->where('building_id', $this->world->buildingId)->count())->toBe(1)
            ->and(DB::table('building_access_grants')->where('grantee_organization_id', $this->nextId)->count())->toBe(0);
    });

    it('refuses the vendor that supplies already', function () {
        // Arrange
        recordedChange(['vendor' => $this->next]);

        // Act
        $response = recordChange(['vendor' => $this->next, 'effective_on' => '2026-02-20']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['vendor' => __('supply.vendor_same')]);
    });
});

describe('the list of changes', function () {
    it('shows the building and its vendors what they may do', function (string $role, string $side, array $meta) {
        // Arrange
        recordedChange();
        $this->world->signIn($role, $side === 'owner' ? $this->world->ownerId : $this->world->vendorId);

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.readings.0.reading', '50.000000')
            ->assertJson(['meta' => array_combine(['manages', 'decides', 'changes_vendor'], $meta)]);
    })->with([
        'admin' => ['organization.admin', 'owner', [true, true, true]],
        'manager' => ['building.manager', 'owner', [true, false, false]],
        'vendor' => ['organization.admin', 'vendor', [false, false, false]],
    ]);

    it('is not found by others', function (string $role, bool $stranger) {
        // Arrange
        $this->world->signIn($role, $stranger ? TestRecords::organization() : $this->world->ownerId);

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertNotFound();
    })->with([['building.caretaker', false], ['organization.admin', true]]);
});

describe('verifying and cancelling', function () {
    it('lets the admin verify, also an own one', function (bool $rowLevelSecurity) {
        // Arrange
        $id = recordedChange();
        $user = $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'verified')->assertJsonPath('data.verified_by.id', $user->public_id);
    })->with('supply change layers');

    it('is not for the manager', function () {
        // Arrange
        $id = recordedChange();
        $this->world->signIn('building.manager', $this->world->ownerId);

        // Act
        $response = $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertForbidden();
    });

    it('cancels a verified one with a reason, and frees the day', function () {
        // Arrange
        $id = recordedChange();
        $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified'])->assertOk();

        // Act
        $silent = $this->putJson("{$this->url}/{$id}/status", ['status' => 'cancelled']);
        $response = $this->putJson("{$this->url}/{$id}/status", ['status' => 'cancelled', 'reason' => 'Typed wrong']);

        // Assert
        $silent->assertUnprocessable()->assertJsonValidationErrors('reason');
        $response->assertOk()->assertJsonPath('data.status', 'cancelled');
        recordChange()->assertCreated();
    });

    it('does not move a cancelled one', function () {
        // Arrange
        $id = recordedChange();
        $this->putJson("{$this->url}/{$id}/status", ['status' => 'cancelled', 'reason' => 'Typed wrong'])->assertOk();

        // Act
        $response = $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('supply.change_move_refused')]);
    });

    it('refuses what was contradicted since', function (Closure $since, string $message) {
        // Arrange
        $id = recordedChange(['readings' => [['meter_id' => $this->main, 'reading' => 50], ['meter_id' => $this->flat['meter'], 'reading' => 300]]]);
        behindTheApi();
        $since($this);
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __($message)]);
    })->with([
        'a lower reading' => [fn ($test) => $test->world->february([[$test->flat, 280]]), 'M-A-1'],
        'another vendor' => [function ($test) {
            DB::table('building_vendor_assignments')->where('id', $test->world->assignmentId)->update(['valid_to' => '2026-02-09', 'status' => 'ended']);
            TestRecords::vendorAssignment($test->world->buildingId, '2026-02-10', ['vendor_organization_id' => $test->nextId]);
        }, 'supply.change_vendor_gone'],
    ]);

    it('refuses once the days are billed', function () {
        // Arrange
        $id = recordedChange();
        TestRecords::billingCycle($this->world->february([[$this->flat, 280]]));
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => '2026-02-28']);
    });
});

it('lets two vendors bill a month by the readings of the change, and no more than was used', function () {
    // Arrange: read on 1 February, 90 m3 until the change, 280 m3 since
    $flat = $this->world->flat('B-1', '2026-02-01');
    $id = recordedChange(['vendor' => $this->next, 'readings' => [['meter_id' => $this->main, 'reading' => 50], ['meter_id' => $flat['meter'], 'reading' => 90]]]);
    $this->putJson("{$this->url}/{$id}/status", ['status' => 'verified'])->assertOk();
    $this->world->signIn('organization.admin', $this->nextId);
    $rate = $this->postJson("{$this->world->url}/tariffs", ['name' => 'Next', 'unit' => 'm3', 'rate' => 40, 'effective_from' => '2026-02-15'])->json('data.id');
    $this->putJson("{$this->world->url}/tariffs/{$rate}/status", ['status' => 'approved'])->assertOk();
    $periodId = $this->world->february([[$flat, 370]]);

    // Act
    $billed = [];
    foreach ([$this->world->vendorId, $this->nextId] as $vendor) {
        $this->world->signIn('organization.admin', $vendor);
        $cycle = $this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
        $this->putJson("{$this->world->url}/billing-cycles/{$cycle}/status", ['status' => 'approved'])->assertOk();
        $billed[] = (float) $this->getJson("{$this->world->url}/billing-cycles/{$cycle}/invoices")->json('data.0.consumption');
    }

    // Assert
    expect($billed)->toBe([90.0, 280.0]);
    $this->world->signIn('organization.admin', $this->world->ownerId);
    $this->getJson("{$this->world->url}/billing-cycles")->assertJsonCount(2, 'data')->assertJsonPath('data.1.vendor', 'Next Gas');
});
