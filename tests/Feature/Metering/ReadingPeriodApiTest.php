<?php

/**
 * The reading periods of a building (D80-7E, V7.56): opened one after
 * another, moved from collecting to locked, and the meters to read in each.
 * Written with reading_period.manage and the permission of the move, read
 * with reading.view. Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['timezone' => 'Asia/Dhaka']);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id').'/reading-periods';
});

dataset('reading period layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnPeriodsAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
{
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    $buildingId === null
        ? TestRecords::membershipRole($membershipId, $role)
        : TestRecords::buildingRole($membershipId, $buildingId, $role);
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * Moves a period through the given statuses in the database.
 *
 * @param  list<string>  $statuses
 */
function periodThrough(int $periodId, array $statuses): int
{
    foreach ($statuses as $status) {
        DB::table('reading_periods')->where('id', $periodId)->update(['status' => $status]);
    }

    return $periodId;
}

/**
 * A meter of the building in a new flat from the given day.
 *
 * @param  array<string, mixed>  $placement
 */
function placedMeter(int $buildingId, string $number, string $from = '2026-01-01', array $placement = []): int
{
    $meterId = TestRecords::meter($buildingId, ['meter_number' => $number]);
    TestRecords::meterAssignment($meterId, TestRecords::flat($buildingId, ['code' => 'F-'.$number]), $from, $placement);

    return $meterId;
}

/**
 * A period whose last day in Dhaka is the day after tomorrow. The clock may
 * only go forward in a test: the licence refuses one set back.
 */
function periodEndingSoon(int $buildingId): int
{
    $lastDay = CarbonImmutable::now('Asia/Dhaka')->addDays(2);

    return TestRecords::readingPeriod($buildingId, 1, [
        'period_year' => $lastDay->year, 'period_month' => $lastDay->month,
        'starts_on' => $lastDay->subDays(9)->toDateString(), 'ends_on' => $lastDay->toDateString(),
    ]);
}

function periodStatus(int $periodId): string
{
    DB::statement('RESET ROLE');

    return DB::table('reading_periods')->where('id', $periodId)->value('status');
}

describe('opening a period', function () {
    it('starts the first one on the given day, to the end of that month', function (bool $rowLevelSecurity) {
        // Arrange
        workOnPeriodsAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, ['starts_on' => '2026-10-05']);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['year' => 2026, 'month' => 10, 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-31', 'status' => 'open']]);
    })->with('reading period layers');

    it('starts the next one the day after an approved one', function () {
        // Arrange
        TestRecords::approvedReadingPeriod($this->buildingId, 9);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['ends_on' => '2026-10-15']);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['starts_on' => '2026-10-01', 'ends_on' => '2026-10-15']]);
    });

    it('takes the month of a cancelled one again', function () {
        // Arrange
        TestRecords::approvedReadingPeriod($this->buildingId, 9);
        periodThrough(TestRecords::readingPeriod($this->buildingId, 10), ['cancelled']);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url);

        // Assert
        $response->assertCreated()->assertJsonPath('data.starts_on', '2026-10-01');
    });

    it('names a period across two months after its last day', function () {
        // Arrange
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['starts_on' => '2025-12-26', 'ends_on' => '2026-01-25']);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['year' => 2026, 'month' => 1]]);
    });

    it('refuses days that do not fit the first one', function (array $days, string $field) {
        // Arrange
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, $days);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'no first day' => [[], 'starts_on'],
        'in the future' => [['starts_on' => '2999-01-01'], 'starts_on'],
        'ending before it starts' => [['starts_on' => '2026-10-05', 'ends_on' => '2026-10-04'], 'ends_on'],
        'longer than a month' => [['starts_on' => '2026-10-05', 'ends_on' => '2026-11-05'], 'ends_on'],
    ]);

    it('refuses a gap after the one before', function () {
        // Arrange
        TestRecords::approvedReadingPeriod($this->buildingId, 9);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['starts_on' => '2026-10-02']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['starts_on' => __('metering.period_first_day_fixed', ['day' => '2026-10-01'])]);
    });

    it('waits until the one before is approved', function () {
        // Arrange
        periodThrough(TestRecords::readingPeriod($this->buildingId, 9), ['collecting', 'review']);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['period' => __('metering.period_previous_open')]);
    });

    it('waits for its first day in the building', function (int $days, string $time, int $status) {
        // Arrange
        periodThrough(periodEndingSoon($this->buildingId), ['collecting', 'review', 'approved']);
        workOnPeriodsAs('organization.admin', $this->organizationId);
        $this->travelTo(CarbonImmutable::now('Asia/Dhaka')->addDays($days)->setTimeFromTimeString($time)->utc());

        // Act
        $response = test()->postJson($this->url);

        // Assert
        $response->assertStatus($status);
    })->with(['the evening before in Dhaka' => [2, '23:59', 422], 'midnight in Dhaka' => [3, '00:00', 201]]);
});

describe('moving a period', function () {
    it('goes from open to locked', function (bool $rowLevelSecurity) {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        workOnPeriodsAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $statuses = array_map(fn (string $status) => test()->putJson("{$this->url}/{$periodId}/status", ['status' => $status])->assertOk()->json('data.status'),
            ['collecting', 'review', 'approved', 'locked']);

        // Assert
        expect($statuses)->toBe(['collecting', 'review', 'approved', 'locked']);
    })->with('reading period layers');

    it('refuses a step the period may not take', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'approved']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('metering.period_move_refused')]);
    });

    it('is reviewed from its last day', function (int $days, string $time, int $status) {
        // Arrange
        $periodId = periodThrough(periodEndingSoon($this->buildingId), ['collecting']);
        workOnPeriodsAs('organization.admin', $this->organizationId);
        $this->travelTo(CarbonImmutable::now('Asia/Dhaka')->addDays($days)->setTimeFromTimeString($time)->utc());

        // Act
        $response = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'review']);

        // Assert
        $response->assertStatus($status);
    })->with(['the day before in Dhaka' => [1, '23:59', 422], 'its last day in Dhaka' => [2, '00:00', 200]]);

    it('asks for a reason to go back or cancel', function (array $through, string $status) {
        // Arrange
        $periodId = periodThrough(TestRecords::readingPeriod($this->buildingId), $through);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $without = test()->putJson("{$this->url}/{$periodId}/status", ['status' => $status, 'reason' => ' ']);
        $with = test()->putJson("{$this->url}/{$periodId}/status", ['status' => $status, 'reason' => 'Two flats were skipped']);

        // Assert
        $without->assertUnprocessable()->assertJsonValidationErrors('reason');
        $with->assertOk()->assertJsonPath('data.status', $status);
    })->with(['back to collecting' => [['collecting', 'review'], 'collecting'], 'cancelled' => [['collecting'], 'cancelled']]);

    it('is not cancelled while a reading counts', function () {
        // Arrange
        $periodId = periodThrough(TestRecords::readingPeriod($this->buildingId), ['collecting']);
        TestRecords::meterReading($periodId);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'cancelled', 'reason' => 'Opened by mistake']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('metering.period_has_readings')]);
    });

    it('is not approved while a reading waits for a decision', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        TestRecords::meterReading($periodId, placedMeter($this->buildingId, 'M-1'));
        periodThrough($periodId, ['collecting', 'review']);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'approved', 'reason' => 'In a hurry']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => trans_choice('metering.period_undecided', 1)]);
    });

    it('counts the waiting readings in the digits of the reader', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        foreach (['M-1', 'M-2', 'M-3'] as $meter) {
            TestRecords::meterReading($periodId, placedMeter($this->buildingId, $meter));
        }
        periodThrough($periodId, ['collecting', 'review']);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'approved'], ['Accept-Language' => 'bn']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => '৩টি রিডিং এখনো সিদ্ধান্তের অপেক্ষায়।']);
    });

    it('is approved without a meter only for a reason, which is kept', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        TestRecords::approvedMeterReading($periodId, placedMeter($this->buildingId, 'M-1'));
        placedMeter($this->buildingId, 'M-2');
        periodThrough($periodId, ['collecting', 'review']);
        workOnPeriodsAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $without = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'approved']);
        $with = test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'approved', 'reason' => 'Flat locked']);

        // Assert
        $without->assertUnprocessable()->assertJsonValidationErrors(['reason' => trans_choice('metering.period_missing_reason', 1)]);
        $with->assertOk();
        DB::statement('RESET ROLE');
        expect(DB::table('status_change_logs')->where(['entity_name' => 'reading_periods', 'to_status' => 'approved'])->value('reason'))->toBe('Flat locked');
    });

    it('is locked and cancelled only by an organization admin', function (array $through, string $status) {
        // Arrange
        $periodId = periodThrough(TestRecords::readingPeriod($this->buildingId), $through);
        workOnPeriodsAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->putJson("{$this->url}/{$periodId}/status", ['status' => $status, 'reason' => 'Because']);

        // Assert
        $response->assertForbidden();
        expect(periodStatus($periodId))->not->toBe($status);
    })->with(['locked' => [['collecting', 'review', 'approved'], 'locked'], 'cancelled' => [[], 'cancelled']]);
});

describe('the meters to read', function () {
    it('are those in place on the last day, each with its reading', function (bool $rowLevelSecurity) {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        $readId = placedMeter($this->buildingId, 'M-1');
        placedMeter($this->buildingId, 'M-2', '2026-10-31');
        placedMeter($this->buildingId, 'M-3', '2026-01-01', ['valid_to' => '2026-10-30']);
        placedMeter($this->buildingId, 'M-4', '2026-11-01');
        TestRecords::meter($this->buildingId, ['meter_number' => 'M-5']);
        TestRecords::meterReading($periodId, $readId);
        workOnPeriodsAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->url}/{$periodId}/meters");

        // Assert
        $response->assertOk()->assertJsonCount(2, 'data')->assertJson(['data' => [
            ['meter' => ['id' => $readId, 'meter_number' => 'M-1'], 'flat' => ['code' => 'F-M-1'], 'state' => 'undecided', 'reading' => ['status' => 'submitted', 'consumption' => '10.000000']],
            ['meter' => ['meter_number' => 'M-2'], 'state' => 'missing', 'reading' => null],
        ]]);
    })->with('reading period layers');

    it('are missing again once their reading is rejected', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        $readingId = TestRecords::meterReading($periodId, placedMeter($this->buildingId, 'M-1'));
        DB::table('meter_readings')->where('id', $readingId)->update(['status' => 'rejected']);
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->url}/{$periodId}/meters");

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.state', 'missing');
    });

    it('are filtered by state and found by flat', function (string $query, array $numbers) {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        TestRecords::approvedMeterReading($periodId, placedMeter($this->buildingId, 'M-1'));
        placedMeter($this->buildingId, 'M-2');
        placedMeter($this->buildingId, 'M-3');
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->url}/{$periodId}/meters?{$query}");

        // Assert
        expect($response->assertOk()->json('data.*.meter.meter_number'))->toBe($numbers);
    })->with([
        'missing' => ['filter[state]=missing', ['M-2', 'M-3']],
        'approved' => ['filter[state]=approved', ['M-1']],
        'by flat' => ['search=f-m-3', ['M-3']],
    ]);

    it('come with the reading the next one follows', function (bool $rowLevelSecurity) {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId, 11);
        $earlierId = placedMeter($this->buildingId, 'M-1');
        TestRecords::approvedMeterReading(TestRecords::readingPeriod($this->buildingId, 10), $earlierId, ['current_reading' => 40, 'consumption' => 40, 'reading_taken_at' => '2026-10-31 06:00:00+00']);
        $newId = TestRecords::meter($this->buildingId, ['meter_number' => 'M-2', 'initial_reading' => 7, 'rollover_max' => 9999]);
        TestRecords::meterAssignment($newId, TestRecords::flat($this->buildingId, ['code' => 'F-M-2']), '2026-01-01');
        $readId = placedMeter($this->buildingId, 'M-3');
        TestRecords::meterReading($periodId, $readId, ['previous_reading' => 5, 'current_reading' => 15, 'consumption' => 10]);
        workOnPeriodsAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->url}/{$periodId}/meters");

        // Assert
        expect($response->assertOk()->json('data.*.last_reading'))->toBe(['40.000000', '7.000000', '5.000000'])
            ->and((float) $response->json('data.1.rollover_max'))->toBe(9999.0)
            ->and($response->json('data.0.rollover_max'))->toBeNull();
    })->with('reading period layers');

    it('are counted on the period', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        TestRecords::approvedMeterReading($periodId, placedMeter($this->buildingId, 'M-1'));
        TestRecords::meterReading($periodId, placedMeter($this->buildingId, 'M-2'));
        placedMeter($this->buildingId, 'M-3');
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->url}/{$periodId}");

        // Assert
        $response->assertOk()->assertJsonPath('meta', ['manages' => true, 'meters' => ['expected' => 3, 'read' => 2, 'missing' => 1, 'undecided' => 1]]);
    });
});

describe('who reaches the periods', function () {
    it('lists them newest first, and tells a caretaker they only read', function () {
        // Arrange
        TestRecords::approvedReadingPeriod($this->buildingId, 9);
        TestRecords::readingPeriod($this->buildingId, 10);
        workOnPeriodsAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->postJson($this->url);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        expect($list->json('data.*.month'))->toBe([10, 9]);
        $write->assertNotFound();
    });

    it('keeps another organization out', function (bool $rowLevelSecurity) {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId);
        workOnPeriodsAs('organization.admin', TestRecords::organization(), rowLevelSecurity: $rowLevelSecurity);

        // Act
        $responses = [
            test()->getJson($this->url),
            test()->getJson("{$this->url}/{$periodId}"),
            test()->getJson("{$this->url}/{$periodId}/meters"),
            test()->postJson($this->url, ['starts_on' => '2026-10-01']),
            test()->putJson("{$this->url}/{$periodId}/status", ['status' => 'collecting']),
        ];

        // Assert
        foreach ($responses as $response) {
            $response->assertNotFound();
        }
    })->with('reading period layers');

    it('says on which days the meters are read', function () {
        // Arrange
        $periodId = TestRecords::readingPeriod($this->buildingId, 10);
        workOnPeriodsAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->getJson("{$this->url}/{$periodId}");

        // Assert
        $response->assertOk()->assertJsonPath('data.reading_days', ['first' => '2026-10-26', 'last' => '2026-11-07']);
    });

    it('does not find a period of another building', function () {
        // Arrange
        $otherId = TestRecords::readingPeriod(TestRecords::building($this->organizationId));
        workOnPeriodsAs('organization.admin', $this->organizationId);

        // Act
        $read = test()->getJson("{$this->url}/{$otherId}/meters");
        $write = test()->putJson("{$this->url}/{$otherId}/status", ['status' => 'collecting']);

        // Assert
        $read->assertNotFound();
        $write->assertNotFound();
    });

    it('lets a building manager\'s organization write under its grant, no other', function (string $accessRole, int $status) {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => $accessRole]);
        workOnPeriodsAs('organization.admin', $granteeId);

        // Act
        $response = test()->postJson($this->url, ['starts_on' => '2026-10-01']);

        // Assert
        $response->assertStatus($status);
    })->with(['building manager' => ['building_manager', 201], 'gas vendor' => ['gas_vendor', 404]]);
});
