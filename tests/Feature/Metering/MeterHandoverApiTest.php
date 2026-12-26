<?php

/**
 * Whom a placed meter is billed to (D80-7D, V7.55): handed over with one
 * reading, ended with the occupancy or the placement, carried over to a new
 * meter, cancelled while unused. Written with meter.manage, read with
 * meter.view and occupancy.view. Under row-level security and by the
 * application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['timezone' => 'Asia/Dhaka']);
    $this->flatId = TestRecords::flat($this->buildingId, ['code' => 'A-1']);
    $this->meterId = TestRecords::meter($this->buildingId, ['meter_number' => 'M-1']);
    $this->placementId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['opening_reading' => 10]);
    $this->firstId = TestRecords::occupancy($this->flatId, '2026-01-01');
    $this->nextId = TestRecords::occupancy($this->flatId, '2026-03-01');
    $this->buildingUrl = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id');
    $this->url = "{$this->buildingUrl}/meters/{$this->meterId}";
});

dataset('meter handover layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function handOverMetersAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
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
 * The handovers written so far, oldest first.
 *
 * @return list<array{int, string, string|null, float, float|null, string}>
 */
function writtenHandovers(): array
{
    DB::statement('RESET ROLE');

    return DB::table('meter_occupancy_assignments')->orderBy('id')->get()
        ->map(fn (object $row): array => [(int) $row->flat_occupancy_id, $row->valid_from, $row->valid_to, (float) $row->opening_reading,
            $row->closing_reading === null ? null : (float) $row->closing_reading, $row->status])->all();
}

describe('handing a meter over', function () {
    it('bills it to an occupant of its flat', function (bool $rowLevelSecurity) {
        // Arrange
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-01-01', 'reading' => 10, 'note' => 'Keys given']);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['placement_id' => $this->placementId, 'occupancy' => ['id' => $this->firstId, 'occupancy_type' => 'tenant'],
            'valid_from' => '2026-01-01', 'valid_to' => null, 'opening_reading' => '10.000000', 'note' => 'Keys given', 'status' => 'active']]);
        expect($response->json('data.occupancy.customer.name'))->not->toBeNull();
    })->with('meter handover layers');

    it('closes the occupant before with the same reading, the day before', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01', ['opening_reading' => 10]);
        handOverMetersAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->nextId, 'handed_over_on' => '2026-04-01', 'reading' => 55.5]);

        // Assert
        $response->assertCreated();
        expect(writtenHandovers())->toBe([
            [$this->firstId, '2026-01-01', '2026-03-31', 10.0, 55.5, 'active'],
            [$this->nextId, '2026-04-01', null, 55.5, null, 'active'],
        ]);
    })->with('meter handover layers');

    it('refuses what does not fit, and changes nothing', function (array $details, string $field) {
        // Arrange
        TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-02-01', ['opening_reading' => 20]);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->nextId, 'handed_over_on' => '2026-04-01', 'reading' => 55, ...$details]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        expect(writtenHandovers())->toBe([[$this->firstId, '2026-02-01', null, 20.0, null, 'active']]);
    })->with([
        'before the occupant moved in' => [['handed_over_on' => '2026-02-20'], 'handed_over_on'],
        'before the meter was placed' => [['handed_over_on' => '2025-12-31'], 'handed_over_on'],
        'in the future' => [['handed_over_on' => '2999-01-01'], 'handed_over_on'],
        'no reading' => [['reading' => null], 'reading'],
        'below the opening reading' => [['reading' => 19], 'reading'],
        'no occupant' => [['occupancy_id' => null], 'occupancy_id'],
        'an unknown occupant' => [['occupancy_id' => 0], 'occupancy_id'],
    ]);

    it('takes only an owner or tenant of that flat', function (string $case) {
        // Arrange
        $occupancyId = match ($case) {
            'contact' => TestRecords::occupancy($this->flatId, '2026-01-01', ['occupancy_type' => 'authorized_contact']),
            'another flat' => TestRecords::occupancy(TestRecords::flat($this->buildingId), '2026-01-01'),
            'cancelled' => $this->firstId,
        };
        if ($case === 'cancelled') {
            DB::table('flat_occupancies')->where('id', $occupancyId)->update(['status' => 'cancelled']);
        }
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $occupancyId, 'handed_over_on' => '2026-04-01', 'reading' => 55]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['occupancy_id' => __('metering.handover_occupancy_unknown')]);
    })->with(['contact', 'another flat', 'cancelled']);

    it('refuses the occupant it is billed to already', function () {
        // Arrange
        TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01', ['opening_reading' => 10]);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-04-01', 'reading' => 55]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['occupancy_id' => __('metering.handover_same_occupancy')]);
    });

    it('refuses a meter that is in no flat', function () {
        // Arrange
        $meterId = TestRecords::meter($this->buildingId, ['meter_type' => 'main']);
        TestRecords::meterAssignment($meterId, null, '2026-01-01');
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->buildingUrl}/meters/{$meterId}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-04-01', 'reading' => 55]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['meter' => __('metering.handover_needs_flat')]);
    });

    it('follows on from the last known reading', function (string $day, int $reading, ?string $field) {
        // Arrange: billed until 31 March at 40
        TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01', ['opening_reading' => 10, 'valid_to' => '2026-03-31', 'closing_reading' => 40]);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->nextId, 'handed_over_on' => $day, 'reading' => $reading]);

        // Assert
        $field === null ? $response->assertCreated() : $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'the next day, the same' => ['2026-04-01', 40, null],
        'the next day, another' => ['2026-04-01', 41, 'reading'],
        'after an empty time, higher' => ['2026-05-01', 41, null],
        'after an empty time, lower' => ['2026-05-01', 39, 'reading'],
        'on a day already billed' => ['2026-03-31', 40, 'handed_over_on'],
    ]);

    it('starts with the reading the meter was placed with', function () {
        // Arrange
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-01-01', 'reading' => 12]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['reading' => __('metering.handover_reading_differs', ['reading' => '10'])]);
    });
});

describe('ending an occupancy a meter is billed to', function () {
    beforeEach(function () {
        $this->handoverId = TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-02-01', ['opening_reading' => 20]);
        $this->statusUrl = "{$this->buildingUrl}/flats/{$this->flatId}/occupancies/{$this->firstId}/status";
    });

    it('takes the last reading and closes the meter with it', function (bool $rowLevelSecurity) {
        // Arrange
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->putJson($this->statusUrl, ['status' => 'ended', 'valid_to' => '2026-05-31', 'closing_reading' => 70]);

        // Assert
        $response->assertOk()->assertJson(['data' => ['status' => 'ended', 'valid_to' => '2026-05-31', 'meter' => null]]);
        expect(writtenHandovers())->toBe([[$this->firstId, '2026-02-01', '2026-05-31', 20.0, 70.0, 'active']]);
    })->with('meter handover layers');

    it('refuses a reading or day that does not fit', function (array $details, string $field) {
        // Arrange
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->statusUrl, ['status' => 'ended', 'valid_to' => '2026-05-31', 'closing_reading' => 70, ...$details]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        DB::statement('RESET ROLE');
        expect(DB::table('flat_occupancies')->where('id', $this->firstId)->value('status'))->toBe('active');
    })->with([
        'no reading' => [['closing_reading' => null], 'closing_reading'],
        'below the opening reading' => [['closing_reading' => 19], 'closing_reading'],
        'before the handover' => [['valid_to' => '2026-01-31'], 'valid_to'],
        'in the future' => [['valid_to' => '2999-01-01'], 'valid_to'],
    ]);

    it('takes a reason in place of the reading of a faulty meter', function (array $details, ?string $field) {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update(['status' => 'faulty']);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->statusUrl, ['status' => 'ended', 'valid_to' => '2026-05-31', ...$details]);

        // Assert
        $field === null ? $response->assertOk() : $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with(['nothing' => [[], 'reason'], 'a reason' => [['reason' => 'Dial broken'], null]]);

    it('is refused before the last day of an earlier handover', function () {
        // Arrange
        DB::table('meter_occupancy_assignments')->where('id', $this->handoverId)->update(['valid_to' => '2026-04-30', 'closing_reading' => 60]);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->statusUrl, ['status' => 'ended', 'valid_to' => '2026-04-15']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['valid_to' => __('metering.handover_ends_later', ['day' => '2026-04-30'])]);
    });

    it('needs meter.manage too', function () {
        // Arrange: no built-in role has occupancy.manage alone
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'manageMeters' ? false : null);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->statusUrl, ['status' => 'ended', 'valid_to' => '2026-05-31', 'closing_reading' => 70]);

        // Assert
        $response->assertForbidden();
    });

    it('cannot be cancelled instead', function () {
        // Arrange
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->statusUrl, ['status' => 'cancelled']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('buildings.occupancy_has_meter')]);
    });

    it('is told by the list of occupancies', function () {
        // Arrange
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->buildingUrl}/flats/{$this->flatId}/occupancies");

        // Assert
        $response->assertOk()->assertJsonPath('data.0.meter', null)->assertJsonPath('data.1.meter', [
            'id' => $this->meterId, 'meter_number' => 'M-1', 'status' => 'active', 'billed_from' => '2026-02-01', 'opening_reading' => '20.000000',
        ]);
    });
});

it('refuses a reading for an occupancy no meter is billed to', function () {
    // Arrange
    handOverMetersAs('organization.admin', $this->organizationId);

    // Act
    $response = test()->putJson("{$this->buildingUrl}/flats/{$this->flatId}/occupancies/{$this->firstId}/status",
        ['status' => 'ended', 'valid_to' => '2026-05-31', 'closing_reading' => 70]);

    // Assert
    $response->assertUnprocessable()->assertJsonValidationErrors('closing_reading');
});

describe('a meter that leaves its flat', function () {
    beforeEach(function () {
        TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-02-01', ['opening_reading' => 20]);
        $this->replacement = ['replaced_on' => '2026-06-01', 'closing_reading' => 90,
            'meter' => ['meter_number' => 'M-2', 'measurement_unit' => 'm3', 'meter_factor' => 1, 'initial_reading' => 3]];
    });

    it('closes its occupant with the same reading', function (string $how, bool $rowLevelSecurity) {
        // Arrange
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = $how === 'ended'
            ? test()->putJson("{$this->url}/assignments/{$this->placementId}/end", ['valid_to' => '2026-05-31', 'closing_reading' => 90])
            : test()->putJson("{$this->url}/removal", ['removed_on' => '2026-05-31', 'closing_reading' => 90]);

        // Assert
        $response->assertOk();
        expect(writtenHandovers())->toBe([[$this->firstId, '2026-02-01', '2026-05-31', 20.0, 90.0, 'active']]);
    })->with(['ended', 'removed'])->with('meter handover layers');

    it('hands the occupant to the meter that replaces it', function (bool $rowLevelSecurity) {
        // Arrange
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->postJson("{$this->url}/replacement", $this->replacement);

        // Assert
        $response->assertCreated();
        expect(writtenHandovers())->toBe([
            [$this->firstId, '2026-02-01', '2026-05-31', 20.0, 90.0, 'active'],
            [$this->firstId, '2026-06-01', null, 3.0, null, 'active'],
        ])->and(DB::table('meter_occupancy_assignments')->orderByDesc('id')->value('meter_assignment_id'))
            ->toBe(DB::table('meter_assignments')->where('meter_id', $response->json('data.id'))->value('id'));
    })->with('meter handover layers');

    it('leaves the new meter without an occupant who left the day before', function () {
        // Arrange
        DB::table('flat_occupancies')->where('id', $this->firstId)->update(['valid_to' => '2026-05-31']);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/replacement", $this->replacement);

        // Assert
        $response->assertCreated();
        expect(writtenHandovers())->toHaveCount(1);
    });

    it('is refused when its occupant does not fit', function (array $occupancy, array $details, string $field) {
        // Arrange
        if ($occupancy !== []) {
            DB::table('flat_occupancies')->where('id', $this->firstId)->update($occupancy);
        }
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/removal", ['removed_on' => '2026-05-31', 'closing_reading' => 90, ...$details]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        DB::statement('RESET ROLE');
        expect(DB::table('meters')->where('id', $this->meterId)->value('status'))->toBe('active');
    })->with([
        'before the handover' => [[], ['removed_on' => '2026-01-31'], 'removed_on'],
        'below its opening reading' => [[], ['closing_reading' => 19], 'closing_reading'],
        'after the occupant left' => [['valid_to' => '2026-04-30'], [], 'removed_on'],
    ]);

    it('is refused before the last day of a closed handover', function () {
        // Arrange
        DB::table('meter_occupancy_assignments')->update(['valid_to' => '2026-04-30', 'closing_reading' => 60]);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/removal", ['removed_on' => '2026-04-15', 'closing_reading' => 90]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['removed_on' => __('metering.handover_ends_later', ['day' => '2026-04-30'])]);
    });
});

describe('cancelling a handover', function () {
    beforeEach(function () {
        $this->handoverId = TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01', ['opening_reading' => 10]);
    });

    it('keeps it with the reason and frees its days', function (bool $rowLevelSecurity) {
        // Arrange
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $cancelled = test()->putJson("{$this->url}/handovers/{$this->handoverId}/cancellation", ['reason' => 'Wrong tenant']);
        $again = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->nextId, 'handed_over_on' => '2026-03-01', 'reading' => 30]);

        // Assert
        $cancelled->assertOk()->assertJsonPath('data.status', 'cancelled');
        $again->assertCreated();
        DB::statement('RESET ROLE');
        expect(DB::table('status_change_logs')->where('entity_name', 'meter_occupancy_assignments')->where('record_key', (string) $this->handoverId)->value('reason'))->toBe('Wrong tenant');
    })->with('meter handover layers');

    it('needs a reason', function () {
        // Arrange
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/handovers/{$this->handoverId}/cancellation", []);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    });

    it('is refused when it is cancelled already, followed by another, or in use', function (string $case, string $message) {
        // Arrange
        match ($case) {
            'cancelled' => DB::table('meter_occupancy_assignments')->where('id', $this->handoverId)->update(['status' => 'cancelled']),
            'followed' => [
                DB::table('meter_occupancy_assignments')->where('id', $this->handoverId)->update(['valid_to' => '2026-02-28', 'closing_reading' => 30]),
                TestRecords::meterOccupancyAssignment($this->placementId, $this->nextId, '2026-03-01', ['opening_reading' => 30]),
            ],
            'read' => TestRecords::meterReading(TestRecords::readingPeriod($this->buildingId, 3), $this->meterId,
                ['meter_assignment_id' => $this->placementId, 'meter_occupancy_assignment_id' => $this->handoverId]),
        };
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/handovers/{$this->handoverId}/cancellation", ['reason' => 'Wrong tenant']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['handover' => __($message)]);
    })->with([['cancelled', 'metering.handover_cancelled'], ['followed', 'metering.handover_not_latest'], ['read', 'metering.handover_in_use']]);
});

describe('writing a handover again after it was cancelled', function () {
    it('takes both readings for an occupant who left', function (bool $rowLevelSecurity) {
        // Arrange: 70 was written for 75
        $wrongId = TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01',
            ['opening_reading' => 10, 'valid_to' => '2026-05-31', 'closing_reading' => 70]);
        DB::table('flat_occupancies')->where('id', $this->firstId)->update(['status' => 'ended', 'valid_to' => '2026-05-31']);
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $cancelled = test()->putJson("{$this->url}/handovers/{$wrongId}/cancellation", ['reason' => 'Misread']);
        $again = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-01-01', 'reading' => 10, 'closing_reading' => 75]);

        // Assert
        $cancelled->assertOk();
        $again->assertCreated();
        expect(writtenHandovers())->toBe([
            [$this->firstId, '2026-01-01', '2026-05-31', 10.0, 70.0, 'cancelled'],
            [$this->firstId, '2026-01-01', '2026-05-31', 10.0, 75.0, 'active'],
        ]);
    })->with('meter handover layers');

    it('ends it with the meter that was taken out', function (?int $closing, ?string $field) {
        // Arrange
        DB::table('meter_assignments')->where('id', $this->placementId)->update(['valid_to' => '2026-05-31', 'closing_reading' => 90]);
        DB::table('meters')->where('id', $this->meterId)->update(['status' => 'removed']);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-01-01', 'reading' => 10, 'closing_reading' => $closing]);

        // Assert
        $field === null ? $response->assertCreated()->assertJsonPath('data.valid_to', '2026-05-31')
            : $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with(['its last reading' => [90, null], 'another reading' => [80, 'closing_reading'], 'no reading' => [null, 'closing_reading']]);

    it('refuses a last reading that is missing, too low or not due', function (string $status, ?int $closing, string $message) {
        // Arrange
        if ($status === 'ended') {
            DB::table('flat_occupancies')->where('id', $this->firstId)->update(['status' => 'ended', 'valid_to' => '2026-05-31']);
        }
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-01-01', 'reading' => 10, 'closing_reading' => $closing]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['closing_reading' => __($message, ['day' => '2026-05-31', 'reading' => '10'])]);
    })->with([
        'missing' => ['ended', null, 'metering.handover_closing_needed'],
        'too low' => ['ended', 9, 'metering.reading_below_opening'],
        'still there' => ['active', 70, 'metering.handover_not_over'],
    ]);

    it('takes a note in place of the last reading of a faulty meter', function () {
        // Arrange
        DB::table('flat_occupancies')->where('id', $this->firstId)->update(['status' => 'ended', 'valid_to' => '2026-05-31']);
        DB::table('meters')->where('id', $this->meterId)->update(['status' => 'faulty']);
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/handovers", ['occupancy_id' => $this->firstId, 'handed_over_on' => '2026-01-01', 'reading' => 10, 'note' => 'Dial broken']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.closing_reading', null)->assertJsonPath('data.valid_to', '2026-05-31');
    });
});

describe('the handovers of a meter', function () {
    it('are listed newest first, cancelled ones too', function (bool $rowLevelSecurity) {
        // Arrange
        $first = TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01', ['opening_reading' => 10, 'valid_to' => '2026-02-28', 'closing_reading' => 30]);
        $second = TestRecords::meterOccupancyAssignment($this->placementId, $this->nextId, '2026-03-01', ['opening_reading' => 30]);
        DB::table('meter_occupancy_assignments')->where('id', $second)->update(['status' => 'cancelled']);
        handOverMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->url}/handovers");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.id', [$second, $first])->assertJsonPath('data.*.status', ['cancelled', 'active'])
            ->assertJsonPath('data.1.occupancy.id', $this->firstId)->assertJsonPath('meta.manages', true);
    })->with('meter handover layers');

    it('are not found without the permissions there', function (string $role, bool $sameOrganization, bool $rowLevelSecurity) {
        // Arrange
        $handoverId = TestRecords::meterOccupancyAssignment($this->placementId, $this->firstId, '2026-01-01', ['opening_reading' => 10]);
        handOverMetersAs($role, $sameOrganization ? $this->organizationId : TestRecords::organization(),
            $sameOrganization ? $this->buildingId : null, $rowLevelSecurity);

        // Act
        $answers = [
            test()->getJson("{$this->url}/handovers")->status(),
            test()->postJson("{$this->url}/handovers", [])->status(),
            test()->putJson("{$this->url}/handovers/{$handoverId}/cancellation", [])->status(),
        ];

        // Assert
        expect($answers)->toBe([404, 404, 404]);
    })->with(['a caretaker' => ['building.caretaker', true], 'another organization' => ['organization.admin', false]])->with('meter handover layers');

    it('do not include one of another meter', function () {
        // Arrange
        $flatId = TestRecords::flat($this->buildingId);
        $otherId = TestRecords::meterOccupancyAssignment(
            TestRecords::meterAssignment(TestRecords::meter($this->buildingId), $flatId, '2026-01-01'), TestRecords::occupancy($flatId, '2026-01-01'), '2026-01-01');
        handOverMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/handovers/{$otherId}/cancellation", ['reason' => 'Wrong tenant']);

        // Assert
        $response->assertNotFound();
    });
});
