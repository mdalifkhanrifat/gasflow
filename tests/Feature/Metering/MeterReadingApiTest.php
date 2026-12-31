<?php

/**
 * The readings of a period (D80-7E, V7.56): submitted, sent back, submitted
 * again, approved, rejected and corrected. Written with reading.submit,
 * meter_reading.approve and meter_reading.revise, read with reading.view.
 * Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['timezone' => 'Asia/Dhaka']);
    $this->periodId = readingPeriodEnding($this->buildingId, 0);
    $this->meterId = TestRecords::meter($this->buildingId, ['meter_number' => 'M-1', 'meter_factor' => 2]);
    $this->flatId = TestRecords::flat($this->buildingId, ['code' => 'A-1']);
    $this->placementId = TestRecords::meterAssignment($this->meterId, $this->flatId, dhakaDay(-60), ['opening_reading' => 100]);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id')."/reading-periods/{$this->periodId}/readings";
});

dataset('reading layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * The day that many days from today in Dhaka.
 */
function dhakaDay(int $days): string
{
    return CarbonImmutable::now('Asia/Dhaka')->addDays($days)->toDateString();
}

/**
 * A period of 20 days that ends that many days from today, in the given status.
 */
function readingPeriodEnding(int $buildingId, int $days, string $status = 'collecting', int $length = 20): int
{
    $lastDay = CarbonImmutable::parse(dhakaDay($days));
    $id = TestRecords::readingPeriod($buildingId, 1, [
        'period_year' => $lastDay->year, 'period_month' => $lastDay->month,
        'starts_on' => $lastDay->subDays($length - 1)->toDateString(), 'ends_on' => $lastDay->toDateString(),
    ]);
    movePeriodTo($id, $status);

    return $id;
}

function movePeriodTo(int $periodId, string $status): void
{
    $path = match ($status) {
        'open' => [],
        'collecting' => ['collecting'],
        'review' => ['collecting', 'review'],
        'approved' => ['collecting', 'review', 'approved'],
    };
    foreach ($path as $step) {
        DB::table('reading_periods')->where('id', $periodId)->where('status', '<>', $step)->update(['status' => $step]);
    }
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building; gives the user.
 */
function readAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): User
{
    DB::statement('RESET ROLE');
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    $buildingId === null
        ? TestRecords::membershipRole($membershipId, $role)
        : TestRecords::buildingRole($membershipId, $buildingId, $role);
    actAsReader($user, $organizationId, $rowLevelSecurity);

    return $user;
}

function actAsReader(User $user, int $organizationId, bool $rowLevelSecurity = true): void
{
    DB::statement('RESET ROLE');
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * Submits a reading of the test's meter.
 *
 * @param  array<string, mixed>  $overrides
 */
function sendReading(array $overrides = []): TestResponse
{
    return test()->postJson(test()->url, ['meter_id' => test()->meterId, 'reading' => 130, 'idempotency_key' => (string) Str::uuid(), ...$overrides]);
}

/**
 * A reading of the test's meter by somebody else, from 100 to 130.
 *
 * @param  array<string, mixed>  $overrides
 */
function storedReading(string $status = 'submitted', array $overrides = []): int
{
    $id = TestRecords::meterReading(test()->periodId, test()->meterId, [
        'previous_reading' => 100, 'current_reading' => 130, 'meter_factor_snapshot' => 2, 'consumption' => 60, ...$overrides,
    ]);
    if ($status !== 'submitted') {
        DB::table('meter_readings')->where('id', $id)->update(['status' => $status]);
    }

    return $id;
}

/**
 * Bills the test's meter to a new tenant for those days.
 */
function billedTenant(int $from, float $opening, ?int $to = null, ?float $closing = null): int
{
    $occupancyId = TestRecords::occupancy(test()->flatId, dhakaDay($from), $to === null ? [] : ['valid_to' => dhakaDay($to)]);
    $handoverId = TestRecords::meterOccupancyAssignment(test()->placementId, $occupancyId, dhakaDay($from), [
        'opening_reading' => $opening, ...($to === null ? [] : ['valid_to' => dhakaDay($to), 'closing_reading' => $closing]),
    ]);
    if ($to !== null) {
        DB::table('flat_occupancies')->where('id', $occupancyId)->update(['status' => 'ended']);
    }

    return $handoverId;
}

function readingRow(int $id): object
{
    DB::statement('RESET ROLE');

    return DB::table('meter_readings')->where('id', $id)->first();
}

describe('submitting a reading', function () {
    it('works out the rest', function (bool $rowLevelSecurity) {
        // Arrange
        $handoverId = billedTenant(-30, 110);
        $caretaker = readAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = sendReading(['reading' => 130.5, 'note' => 'Glass is dirty']);

        // Assert
        $response->assertCreated()->assertJson(['data' => [
            'period_id' => $this->periodId, 'meter' => ['id' => $this->meterId, 'meter_number' => 'M-1'], 'flat' => ['code' => 'A-1'],
            'status' => 'submitted', 'previous_reading' => '110.000000', 'current_reading' => '130.500000', 'meter_factor' => '2.000000',
            'consumption' => '41.000000', 'rolled_over' => false, 'note' => 'Glass is dirty', 'submitted_by' => ['id' => $caretaker->public_id],
            'decisions' => [], 'corrections' => [],
        ]]);
        expect(readingRow($response->json('data.id')))->meter_assignment_id->toBe($this->placementId)
            ->meter_occupancy_assignment_id->toBe($handoverId)->submitted_by->toBe($caretaker->id);
    })->with('reading layers');

    it('goes on from the reading of the period before', function () {
        // Arrange
        $before = readingPeriodEnding($this->buildingId, -20);
        TestRecords::approvedMeterReading($before, $this->meterId, [
            'previous_reading' => 100, 'current_reading' => 120, 'meter_factor_snapshot' => 2, 'consumption' => 40,
            'reading_taken_at' => dhakaDay(-18).' 10:00:00+06',
        ]);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading();

        // Assert
        $response->assertCreated()->assertJson(['data' => ['previous_reading' => '120.000000', 'consumption' => '20.000000']]);
    });

    it('takes a meter of the building itself', function () {
        // Arrange
        $mainId = TestRecords::meter($this->buildingId, ['meter_type' => 'main', 'initial_reading' => 5]);
        TestRecords::meterAssignment($mainId, null, dhakaDay(-60));
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['meter_id' => $mainId, 'reading' => '8']);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['flat' => null, 'previous_reading' => '5.000000', 'consumption' => '3.000000']]);
    });

    it('reads a time without an offset in the building', function () {
        // Arrange
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['taken_at' => dhakaDay(-1).'T01:30:00']);

        // Assert
        expect(CarbonImmutable::parse($response->assertCreated()->json('data.taken_at'))->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'))
            ->toBe(dhakaDay(-1).' 01:30');
    });

    it('says when the meter started again at 0', function () {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update(['rollover_max' => 999]);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['reading' => 1]);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['rolled_over' => true, 'consumption' => '1800.000000']]);
    });

    it('refuses a reading that does not follow on', function (array $meter, float $reading, string $message, array $replace) {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update($meter);
        billedTenant(-30, 110);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['reading' => $reading]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['reading' => __($message, $replace)]);
    })->with([
        'below the last known' => [['rollover_max' => null], 109.9, 'metering.handover_reading_below', ['reading' => '110']],
        'above the highest' => [['rollover_max' => 999], 1000, 'metering.reading_above_highest', ['reading' => '999']],
    ]);

    it('refuses a reading above a later known one', function () {
        // Arrange: the same tenant, billed anew from today at 120.
        $handoverId = billedTenant(-30, 110);
        DB::table('meter_occupancy_assignments')->where('id', $handoverId)->update(['valid_to' => dhakaDay(-1), 'closing_reading' => 120]);
        $occupancyId = DB::table('meter_occupancy_assignments')->where('id', $handoverId)->value('flat_occupancy_id');
        TestRecords::meterOccupancyAssignment($this->placementId, $occupancyId, dhakaDay(0), ['opening_reading' => 120]);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['reading' => 121, 'taken_at' => dhakaDay(-2).'T10:00:00']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['reading' => __('metering.reading_above_next', ['reading' => '120'])]);
    });

    it('refuses a second reading of the meter, until the first is rejected', function () {
        // Arrange
        $readingId = storedReading();
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $second = sendReading();
        DB::statement('RESET ROLE');
        DB::table('meter_readings')->where('id', $readingId)->update(['status' => 'rejected']);
        useAppRole();
        $afterRejection = sendReading();

        // Assert
        $second->assertUnprocessable()->assertJsonValidationErrors(['meter_id' => __('metering.reading_exists')]);
        $afterRejection->assertCreated();
    });

    it('refuses a meter that is not read in the period', function (string $case, string $message) {
        // Arrange
        $meterId = TestRecords::meter($case === 'elsewhere' ? TestRecords::building($this->organizationId) : $this->buildingId);
        if ($case === 'removed') {
            DB::table('meters')->where('id', $meterId)->update(['status' => 'removed']);
        }
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['meter_id' => $meterId]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['meter_id' => __($message, ['day' => dhakaDay(0)])]);
    })->with([
        'in no place' => ['unplaced', 'metering.reading_meter_not_in_place'],
        'removed' => ['removed', 'metering.meter_ended'],
        'of another building' => ['elsewhere', 'metering.reading_meter_unknown'],
    ]);

    it('is taken only while the period is collecting', function (string $status) {
        // Arrange
        DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'cancelled']);
        $periodId = readingPeriodEnding($this->buildingId, 0, $status);
        $this->url = Str::replace("/{$this->periodId}/", "/{$periodId}/", $this->url);
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = sendReading();

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['period' => __('metering.reading_period_not_collecting')]);
    })->with(['open', 'review', 'approved']);
});

describe('the day of a reading', function () {
    it('lies from 5 days before the last day of the period to 7 after it', function (int $lastDay, int $taken, bool $accepted) {
        // Arrange
        DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'cancelled']);
        $periodId = readingPeriodEnding($this->buildingId, $lastDay);
        $this->url = Str::replace("/{$this->periodId}/", "/{$periodId}/", $this->url);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['taken_at' => dhakaDay($taken).'T00:00:00']);

        // Assert
        $accepted
            ? $response->assertCreated()
            : $response->assertUnprocessable()->assertJsonValidationErrors(['taken_at' => __('metering.reading_day_outside', ['first' => dhakaDay($lastDay - 5), 'last' => dhakaDay($lastDay + 7)])]);
    })->with([
        '5 days before' => [5, 0, true],
        '6 days before' => [6, 0, false],
        '7 days after' => [-7, 0, true],
        '8 days after' => [-8, 0, false],
        'tomorrow' => [0, 1, false],
    ]);

    it('is not before the period starts', function () {
        // Arrange
        DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'cancelled']);
        $periodId = readingPeriodEnding($this->buildingId, 0, length: 3);
        $this->url = Str::replace("/{$this->periodId}/", "/{$periodId}/", $this->url);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['taken_at' => dhakaDay(-3).'T10:00:00']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('taken_at');
    });

    it('is after the last reading of the period before', function () {
        // Arrange
        $before = readingPeriodEnding($this->buildingId, -20);
        TestRecords::approvedMeterReading($before, $this->meterId, [
            'previous_reading' => 100, 'current_reading' => 120, 'meter_factor_snapshot' => 2, 'consumption' => 40,
            'reading_taken_at' => dhakaDay(-2).' 10:00:00+06',
        ]);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $same = sendReading(['taken_at' => dhakaDay(-2).'T18:00:00']);
        $later = sendReading(['taken_at' => dhakaDay(-1).'T18:00:00']);

        // Assert
        $same->assertUnprocessable()->assertJsonValidationErrors(['taken_at' => __('metering.reading_later_exists')]);
        $later->assertCreated();
    });

    it('has the occupant of the last day', function () {
        // Arrange: the period ended yesterday, and so did the tenant.
        DB::table('reading_periods')->where('id', $this->periodId)->update(['status' => 'cancelled']);
        $periodId = readingPeriodEnding($this->buildingId, -1);
        $this->url = Str::replace("/{$this->periodId}/", "/{$periodId}/", $this->url);
        billedTenant(-30, 110, -1, 125);
        billedTenant(0, 125);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $today = sendReading();
        $yesterday = sendReading(['reading' => 125, 'taken_at' => dhakaDay(-1).'T18:00:00']);

        // Assert
        $today->assertUnprocessable()->assertJsonValidationErrors(['taken_at' => __('metering.reading_occupant_changed', ['day' => dhakaDay(-1)])]);
        $yesterday->assertCreated();
    });

    it('has the place of the last day', function () {
        // Arrange: yesterday the meter still was in another flat.
        $movedId = TestRecords::meter($this->buildingId);
        TestRecords::meterAssignment($movedId, TestRecords::flat($this->buildingId), dhakaDay(-60), ['valid_to' => dhakaDay(-1)]);
        TestRecords::meterAssignment($movedId, TestRecords::flat($this->buildingId), dhakaDay(0));
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = sendReading(['meter_id' => $movedId, 'taken_at' => dhakaDay(-1).'T18:00:00']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['taken_at' => __('metering.reading_meter_moved', ['day' => dhakaDay(0)])]);
    });
});

describe('sending a reading twice', function () {
    it('gives the first one again, also once the period moved on', function () {
        // Arrange
        readAs('building.caretaker', $this->organizationId, $this->buildingId);
        $key = (string) Str::uuid();
        $first = sendReading(['idempotency_key' => $key, 'reading' => 130.25]);
        DB::statement('RESET ROLE');
        movePeriodTo($this->periodId, 'review');
        useAppRole();

        // Act
        $again = sendReading(['idempotency_key' => $key, 'reading' => '130.250']);

        // Assert
        $first->assertCreated();
        $again->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
    });

    it('refuses the key for other details', function (array $changed) {
        // Arrange
        readAs('building.caretaker', $this->organizationId, $this->buildingId);
        $key = (string) Str::uuid();
        sendReading(['idempotency_key' => $key])->assertCreated();

        // Act
        $response = sendReading(['idempotency_key' => $key, ...$changed]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key' => __('metering.reading_key_used')]);
    })->with(['another reading' => [['reading' => 131]], 'another note' => [['note' => 'New']], 'another time' => [['taken_at' => '2020-01-01T00:00:00Z']]]);

    it('refuses the key of another organization without showing its reading', function (bool $rowLevelSecurity) {
        // Arrange
        $key = (string) Str::uuid();
        TestRecords::meterReading(TestRecords::readingPeriod(), null, ['idempotency_key' => $key]);
        readAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = sendReading(['idempotency_key' => $key]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key' => __('metering.reading_key_used')]);
    })->with('reading layers');
});

describe('deciding on a reading', function () {
    it('keeps the decision, who took it and why', function (string $periodStatus, string $decision, ?string $reason, bool $rowLevelSecurity) {
        // Arrange
        $readingId = storedReading();
        movePeriodTo($this->periodId, $periodStatus);
        $manager = readAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => $decision, 'reason' => $reason]);

        // Assert
        $response->assertOk()->assertJson(['data' => [
            'status' => $decision, 'decisions' => [['decision' => $decision, 'reason' => $reason, 'decided_by' => ['id' => $manager->public_id]]],
        ]]);
    })->with([
        'approved while collecting' => ['collecting', 'approved', null],
        'approved in review' => ['review', 'approved', null],
        'rejected in review' => ['review', 'rejected', 'Photo of another meter'],
        'sent back in review' => ['review', 'correction_requested', 'Digits are swapped'],
    ])->with('reading layers');

    it('asks why it is refused or sent back', function (string $decision) {
        // Arrange
        $readingId = storedReading();
        readAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => $decision, 'reason' => ' ']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    })->with(['rejected', 'correction_requested']);

    it('refuses approving one\'s own, except by an organization admin', function (string $role, bool $accepted) {
        // Arrange
        readAs($role, $this->organizationId, $role === 'organization.admin' ? null : $this->buildingId);
        $readingId = sendReading()->assertCreated()->json('data.id');

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'approved']);

        // Assert
        $accepted
            ? $response->assertOk()
            : $response->assertUnprocessable()->assertJsonValidationErrors(['decision' => __('metering.reading_own')]);
    })->with(['building manager' => ['building.manager', false], 'organization admin' => ['organization.admin', true]]);

    it('lets a manager reject their own', function () {
        // Arrange
        readAs('building.manager', $this->organizationId, $this->buildingId);
        $readingId = sendReading()->assertCreated()->json('data.id');

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'rejected', 'reason' => 'Wrong meter']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'rejected');
    });

    it('is taken once', function () {
        // Arrange
        $readingId = storedReading('approved');
        readAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'rejected', 'reason' => 'Changed my mind']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['decision' => __('metering.reading_not_waiting')]);
    });

    it('does not approve one whose previous reading or occupant changed since', function () {
        // Arrange
        $readingId = storedReading();
        billedTenant(-3, 110);
        readAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $approve = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'approved']);
        $return = test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'correction_requested', 'reason' => 'New tenant']);

        // Assert
        $approve->assertUnprocessable()->assertJsonValidationErrors(['decision' => __('metering.reading_outdated')]);
        $return->assertOk();
    });
});

describe('submitting a returned reading again', function () {
    it('works the rest out anew, in the name of who submits it', function (bool $rowLevelSecurity) {
        // Arrange
        $takenAt = dhakaDay(-1).' 10:00:00+06';
        $readingId = storedReading('correction_requested', ['notes' => 'Behind the door', 'reading_taken_at' => $takenAt]);
        $handoverId = billedTenant(-3, 110);
        $manager = readAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}", ['reading' => 125]);

        // Assert
        $response->assertOk()->assertJson(['data' => [
            'id' => $readingId, 'status' => 'submitted', 'previous_reading' => '110.000000', 'consumption' => '30.000000',
            'note' => 'Behind the door', 'submitted_by' => ['id' => $manager->public_id],
        ]]);
        expect(CarbonImmutable::parse($response->json('data.taken_at'))->equalTo($takenAt))->toBeTrue()
            ->and(readingRow($readingId)->meter_occupancy_assignment_id)->toBe($handoverId);
    })->with('reading layers');

    it('is only for a returned one, while collecting', function (string $status, string $periodStatus, string $field) {
        // Arrange
        $readingId = storedReading($status);
        movePeriodTo($this->periodId, $periodStatus);
        readAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->putJson("{$this->url}/{$readingId}", ['reading' => 125]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'still waiting' => ['submitted', 'collecting', 'status'],
        'approved' => ['approved', 'collecting', 'status'],
        'in review' => ['correction_requested', 'review', 'period'],
    ]);
});

describe('correcting an approved reading', function () {
    beforeEach(function () {
        $this->correct = fn (int $readingId, array $overrides = []) => test()->postJson("{$this->url}/{$readingId}/correction",
            ['reading' => 113, 'reason' => 'Photo shows 113', 'idempotency_key' => (string) Str::uuid(), ...$overrides]);
    });

    it('supersedes it and submits the right one', function (bool $rowLevelSecurity) {
        // Arrange
        $wrongId = storedReading('approved', ['notes' => 'Behind the door']);
        $admin = readAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = ($this->correct)($wrongId);
        $wrong = test()->getJson("{$this->url}/{$wrongId}");

        // Assert
        $response->assertCreated()->assertJson(['data' => [
            'status' => 'submitted', 'previous_reading' => '100.000000', 'consumption' => '26.000000', 'note' => 'Behind the door',
        ]]);
        $wrong->assertOk()->assertJsonCount(1, 'data.corrections')->assertJson(['data' => ['status' => 'superseded', 'current_reading' => '130.000000', 'corrections' => [
            ['reason' => 'Photo shows 113', 'current_reading' => '113.000000', 'consumption' => '26.000000', 'corrected_by' => ['id' => $admin->public_id]],
        ]]]);
    })->with('reading layers');

    it('is shown on the new reading, with the reason', function () {
        // Arrange
        $wrongId = storedReading('approved');
        $admin = readAs('organization.admin', $this->organizationId);

        // Act
        $response = ($this->correct)($wrongId);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['replaces' => [
            'id' => $wrongId, 'current_reading' => '130.000000', 'reason' => 'Photo shows 113', 'corrected_by' => ['id' => $admin->public_id],
        ]]]);
        test()->getJson("{$this->url}/{$wrongId}")->assertJsonPath('data.replaces', null);
    });

    it('is not shown on a reading made after the corrected one was rejected', function () {
        // Arrange
        $wrongId = storedReading('approved');
        readAs('organization.admin', $this->organizationId);
        $correctedId = ($this->correct)($wrongId)->json('data.id');
        test()->putJson("{$this->url}/{$correctedId}/decision", ['decision' => 'rejected', 'reason' => 'Wrong meter'])->assertOk();

        // Act
        $response = sendReading(['reading' => 120]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.replaces', null);
    });

    it('does not go on from the wrong one when the meter was read again later', function () {
        // Arrange
        $wrongId = storedReading('approved', ['reading_taken_at' => dhakaDay(-3).' 10:00:00+06']);
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = ($this->correct)($wrongId, ['taken_at' => dhakaDay(0).'T00:00:00']);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['previous_reading' => '100.000000', 'consumption' => '26.000000']]);
    });

    it('leaves the wrong one approved when the right one does not fit', function () {
        // Arrange
        $wrongId = storedReading('approved');
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = ($this->correct)($wrongId, ['reading' => 99]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reading');
        expect(readingRow($wrongId)->status)->toBe('approved')
            ->and(DB::table('meter_reading_revisions')->where('meter_reading_id', $wrongId)->exists())->toBeFalse();
    });

    it('gives the same one again for the same key', function () {
        // Arrange
        $wrongId = storedReading('approved');
        readAs('organization.admin', $this->organizationId);
        $key = (string) Str::uuid();
        $first = ($this->correct)($wrongId, ['idempotency_key' => $key]);

        // Act
        $again = ($this->correct)($wrongId, ['idempotency_key' => $key]);
        $other = ($this->correct)($wrongId, ['idempotency_key' => $key, 'reason' => 'Another reason']);

        // Assert
        $again->assertOk()->assertJsonPath('data.id', $first->assertCreated()->json('data.id'));
        $other->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    });

    it('is only for an approved one, while collecting', function (string $status, string $periodStatus, string $field) {
        // Arrange
        $readingId = storedReading($status);
        movePeriodTo($this->periodId, $periodStatus);
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = ($this->correct)($readingId);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with(['still waiting' => ['submitted', 'collecting', 'status'], 'in review' => ['approved', 'review', 'period']]);

    it('is refused once the meter left', function () {
        // Arrange
        $wrongId = storedReading('approved');
        DB::table('meters')->where('id', $this->meterId)->update(['status' => 'removed']);
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = ($this->correct)($wrongId);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['meter_id' => __('metering.meter_ended')]);
    });
});

describe('who reaches the readings', function () {
    it('lets each role do its part', function (string $role, array $statuses) {
        // Arrange
        $readingId = storedReading('approved');
        readAs($role, $this->organizationId, $role === 'organization.admin' ? null : $this->buildingId);

        // Act: empty bodies, so what is reached answers 422.
        $reached = [
            'read' => test()->getJson("{$this->url}/{$readingId}")->status(),
            'submit' => test()->postJson($this->url)->status(),
            'again' => test()->putJson("{$this->url}/{$readingId}")->status(),
            'decide' => test()->putJson("{$this->url}/{$readingId}/decision")->status(),
            'correct' => test()->postJson("{$this->url}/{$readingId}/correction")->status(),
        ];

        // Assert
        expect(array_values($reached))->toBe($statuses);
    })->with([
        'caretaker' => ['building.caretaker', [200, 422, 422, 404, 404]],
        'manager' => ['building.manager', [200, 422, 422, 422, 404]],
        'admin' => ['organization.admin', [200, 422, 422, 422, 422]],
    ]);

    it('lets a granted organization do what its grant allows', function (string $accessRole, array $statuses) {
        // Arrange
        $readingId = storedReading();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => $accessRole]);
        readAs('organization.admin', $granteeId);

        // Act
        $reached = [test()->postJson($this->url)->status(), test()->putJson("{$this->url}/{$readingId}/decision")->status()];

        // Assert
        expect($reached)->toBe($statuses);
    })->with([
        'meter reader' => ['meter_reader', [422, 404]],
        'building manager' => ['building_manager', [422, 422]],
        'gas vendor' => ['gas_vendor', [404, 404]],
    ]);

    it('takes a reading under a meter reader grant', function () {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => 'meter_reader']);
        readAs('organization.admin', $granteeId);

        // Act
        $response = sendReading();

        // Assert
        $response->assertCreated();
    });

    it('keeps another organization out', function (bool $rowLevelSecurity) {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', TestRecords::organization(), rowLevelSecurity: $rowLevelSecurity);

        // Act
        $responses = [
            test()->getJson("{$this->url}/{$readingId}"),
            sendReading(),
            test()->putJson("{$this->url}/{$readingId}", ['reading' => 1]),
            test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'approved']),
            test()->postJson("{$this->url}/{$readingId}/correction", ['reading' => 1]),
        ];

        // Assert
        foreach ($responses as $response) {
            $response->assertNotFound();
        }
    })->with('reading layers');

    it('does not find a reading of another period', function () {
        // Arrange
        $otherId = TestRecords::meterReading(readingPeriodEnding($this->buildingId, -20), $this->meterId, [
            'previous_reading' => 100, 'current_reading' => 120, 'meter_factor_snapshot' => 2, 'consumption' => 40,
        ]);
        readAs('organization.admin', $this->organizationId);

        // Act
        $read = test()->getJson("{$this->url}/{$otherId}");
        $decide = test()->putJson("{$this->url}/{$otherId}/decision", ['decision' => 'approved']);

        // Assert
        $read->assertNotFound();
        $decide->assertNotFound();
    });
});

/**
 * A JPEG, left half red and right half blue, whose EXIF says which way up it
 * was taken and holds the text "SECRET-PLACE".
 */
function takenPhoto(int $orientation = 1, int $width = 40, int $height = 20): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height, 0xFF0000);
    imagefilledrectangle($image, intdiv($width, 2), 0, $width, $height, 0x0000FF);
    ob_start();
    imagejpeg($image, null, 100);
    $jpeg = (string) ob_get_clean();

    // Two entries: ImageDescription (its text after the directory) and Orientation.
    $tiff = "II*\0".pack('V', 8).pack('v', 2)
        .pack('vvVV', 0x010E, 2, 13, 38).pack('vvVvv', 0x0112, 3, 1, $orientation, 0).pack('V', 0)."SECRET-PLACE\0";
    $exif = "Exif\0\0".$tiff;

    return UploadedFile::fake()->createWithContent('photo.jpg', substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));
}

function sendPhoto(int $readingId, ?UploadedFile $photo = null): TestResponse
{
    return test()->post(test()->url."/{$readingId}/photo", ['photo' => $photo ?? takenPhoto()], ['Accept' => 'application/json']);
}

/**
 * The colour at a point of the kept photo: red or blue.
 */
function photoColour(GdImage $photo, int $x, int $y): string
{
    $colour = imagecolorsforindex($photo, (int) imagecolorat($photo, $x, $y));

    return $colour['red'] > $colour['blue'] ? 'red' : 'blue';
}

describe('the photo of a reading', function () {
    beforeEach(function () {
        Storage::fake('private');
    });

    it('is kept and shown with the reading', function (bool $rowLevelSecurity) {
        // Arrange
        $readingId = storedReading();
        $caretaker = readAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = sendPhoto($readingId);
        $file = test()->get("{$this->url}/{$readingId}/photo");

        // Assert
        $response->assertOk()->assertJson(['data' => ['id' => $readingId, 'status' => 'submitted', 'photo' => ['mime_type' => 'image/jpeg']]]);
        $file->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        expect($file->headers->get('Cache-Control'))->toContain('private')->toContain('no-cache')
            ->and(strlen($file->streamedContent()))->toBe($response->json('data.photo.size_bytes'));
        DB::statement('RESET ROLE');
        expect((array) DB::table('attachments')->first(['building_id', 'uploaded_by', 'storage_disk', 'visibility']))
            ->toBe(['building_id' => $this->buildingId, 'uploaded_by' => $caretaker->id, 'storage_disk' => 'private', 'visibility' => 'private']);
    })->with('reading layers');

    it('is sent again only when it changed', function () {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);
        sendPhoto($readingId);
        $etag = test()->get("{$this->url}/{$readingId}/photo")->headers->get('ETag');

        // Act
        $same = test()->get("{$this->url}/{$readingId}/photo", ['If-None-Match' => $etag]);
        sendPhoto($readingId, takenPhoto(3));
        $replaced = test()->get("{$this->url}/{$readingId}/photo", ['If-None-Match' => $etag]);

        // Assert
        $same->assertStatus(304);
        $replaced->assertOk();
    });

    it('is optional, and the meters to read say who has one', function () {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);
        $listUrl = str_replace('/readings', '/meters', $this->url);

        // Act
        $without = test()->getJson("{$this->url}/{$readingId}");
        $listedWithout = test()->getJson($listUrl);
        $file = test()->getJson("{$this->url}/{$readingId}/photo");
        sendPhoto($readingId)->assertOk();
        $listedWith = test()->getJson($listUrl);

        // Assert
        $without->assertOk()->assertJsonPath('data.photo', null);
        $file->assertNotFound();
        $listedWithout->assertOk()->assertJsonPath('data.0.reading.has_photo', false);
        $listedWith->assertOk()->assertJsonPath('data.0.reading.has_photo', true);
    });

    it('is not found when its file is gone', function () {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);
        sendPhoto($readingId)->assertOk();
        Storage::disk('private')->deleteDirectory('buildings');

        // Act
        $response = test()->getJson("{$this->url}/{$readingId}/photo");

        // Assert
        $response->assertNotFound();
    });

    it('is a smaller JPEG without where it was taken', function () {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);

        // Act
        sendPhoto($readingId, takenPhoto(width: 2000, height: 1000))->assertOk();
        $kept = test()->get("{$this->url}/{$readingId}/photo")->streamedContent();

        // Assert
        expect(array_slice((array) getimagesizefromstring($kept), 0, 3))->toBe([1600, 800, IMAGETYPE_JPEG])
            ->and($kept)->not->toContain('SECRET-PLACE')->not->toContain('Exif');
    });

    it('stands the right way up', function (int $orientation, array $size, string $topLeft, string $bottomRight) {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);

        // Act
        sendPhoto($readingId, takenPhoto($orientation))->assertOk();
        $kept = imagecreatefromstring(test()->get("{$this->url}/{$readingId}/photo")->streamedContent());

        // Assert
        [$width, $height] = $size;
        expect([imagesx($kept), imagesy($kept)])->toBe($size)
            ->and(photoColour($kept, 2, 2))->toBe($topLeft)
            ->and(photoColour($kept, $width - 3, $height - 3))->toBe($bottomRight);
    })->with([
        'upright' => [1, [40, 20], 'red', 'blue'],
        'mirrored' => [2, [40, 20], 'blue', 'red'],
        'upside down' => [3, [40, 20], 'blue', 'red'],
        'turned right' => [6, [20, 40], 'red', 'blue'],
        'turned left' => [8, [20, 40], 'blue', 'red'],
    ]);

    it('is a JPEG, PNG or WebP', function (string $extension) {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = sendPhoto($readingId, UploadedFile::fake()->image("photo.{$extension}", 30, 30));

        // Assert
        $response->assertOk()->assertJsonPath('data.photo.mime_type', 'image/jpeg');
    })->with(['jpg', 'png', 'webp']);

    it('is refused when it is no usable photo', function (Closure $photo) {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = sendPhoto($readingId, $photo());

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('photo');
        expect(Storage::disk('private')->allFiles())->toBe([]);
    })->with([
        'another image type' => [fn () => UploadedFile::fake()->image('photo.gif')],
        'a page named as a photo' => [fn () => UploadedFile::fake()->createWithContent('photo.jpg', '<html><script>alert(1)</script></html>')],
        'only the start of a WebP' => [fn () => UploadedFile::fake()->createWithContent('photo.webp', substr((string) UploadedFile::fake()->image('p.webp', 200, 200)->getContent(), 0, 40))],
        'above 10 MB' => [fn () => UploadedFile::fake()->image('photo.jpg')->size(10241)],
        // Only its header is read: 50 000 by 50 000 pixels.
        'more pixels than can be opened' => [fn () => UploadedFile::fake()->createWithContent('photo.png', "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 50000, 50000)."\x08\x02\0\0\0".pack('N', crc32('IHDR'.pack('NN', 50000, 50000)."\x08\x02\0\0\0")))],
    ]);

    it('is replaced, and the one before is kept', function () {
        // Arrange
        $readingId = storedReading('correction_requested');
        readAs('building.caretaker', $this->organizationId, $this->buildingId);
        sendPhoto($readingId)->assertOk();

        // Act
        $response = sendPhoto($readingId, takenPhoto(3));

        // Assert
        $response->assertOk();
        expect(Storage::disk('private')->allFiles())->toHaveCount(2);
    });

    it('is stored once when it is sent again', function () {
        // Arrange
        $readingId = storedReading();
        readAs('building.caretaker', $this->organizationId, $this->buildingId);
        sendPhoto($readingId)->assertOk();

        // Act
        $response = sendPhoto($readingId);

        // Assert
        $response->assertOk();
        expect(Storage::disk('private')->allFiles())->toHaveCount(1);
    });

    it('stays once decided or out of collecting, and leaves no file behind', function (string $status, string $periodStatus, string $field) {
        // Arrange
        $readingId = storedReading($status);
        movePeriodTo($this->periodId, $periodStatus);
        readAs('organization.admin', $this->organizationId);

        // Act
        $response = sendPhoto($readingId);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        expect(Storage::disk('private')->allFiles())->toBe([])
            ->and(DB::table('attachments')->exists())->toBeFalse();
    })->with([
        'approved' => ['approved', 'collecting', 'photo'],
        'rejected' => ['rejected', 'collecting', 'photo'],
        'in review' => ['submitted', 'review', 'period'],
    ]);

    it('goes on to the reading that corrects it', function () {
        // Arrange
        $readingId = storedReading();
        readAs('organization.admin', $this->organizationId);
        $photo = sendPhoto($readingId)->assertOk()->json('data.photo');
        test()->putJson("{$this->url}/{$readingId}/decision", ['decision' => 'approved'])->assertOk();

        // Act
        $response = test()->postJson("{$this->url}/{$readingId}/correction", ['reading' => 113, 'reason' => 'Photo shows 113', 'idempotency_key' => (string) Str::uuid()]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.photo', $photo);
    });

    it('is put there only by who may submit readings', function () {
        // Arrange
        $readingId = storedReading();
        readAs('organization.vendor_staff', $this->organizationId);

        // Act
        $send = sendPhoto($readingId);
        $see = test()->getJson("{$this->url}/{$readingId}");

        // Assert
        $send->assertNotFound();
        $see->assertOk();
    });

    it('is out of reach of another organization', function (bool $rowLevelSecurity) {
        // Arrange
        $readingId = storedReading();
        $otherOrganizationId = TestRecords::organization();
        readAs('organization.admin', $this->organizationId);
        sendPhoto($readingId)->assertOk();
        readAs('organization.admin', $otherOrganizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $see = test()->getJson("{$this->url}/{$readingId}/photo");
        $send = sendPhoto($readingId, takenPhoto(3));

        // Assert
        $see->assertNotFound();
        $send->assertNotFound();
        expect(Storage::disk('private')->allFiles())->toHaveCount(1);
    })->with('reading layers');

    it('is not found through another period', function () {
        // Arrange
        $readingId = storedReading();
        $otherPeriodId = readingPeriodEnding($this->buildingId, -20);
        readAs('organization.admin', $this->organizationId);
        sendPhoto($readingId)->assertOk();
        $this->url = str_replace("/{$this->periodId}/", "/{$otherPeriodId}/", $this->url);

        // Act
        $see = test()->getJson("{$this->url}/{$readingId}/photo");
        $send = sendPhoto($readingId);

        // Assert
        $see->assertNotFound();
        $send->assertNotFound();
    });
});
