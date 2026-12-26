<?php

/**
 * Placing, ending, removing and replacing a meter, and its history (D80-7C,
 * V7.54): written with meter.manage, read with meter.view in the building.
 * Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['timezone' => 'Asia/Dhaka']);
    $this->flatId = TestRecords::flat($this->buildingId, ['code' => 'A-1']);
    $this->meterId = TestRecords::meter($this->buildingId, ['meter_number' => 'M-1']);
    $this->url = meterWorkUrl($this->buildingId, $this->meterId);
});

dataset('meter placement layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

function meterWorkUrl(int $buildingId, int $meterId): string
{
    return '/api/v1/buildings/'.DB::table('buildings')->where('id', $buildingId)->value('public_id').'/meters/'.$meterId;
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function placeMetersAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): int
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

    return $user->id;
}

/** @return array<string, mixed> */
function replacementDetails(array $overrides = []): array
{
    return ['replaced_on' => '2026-06-01', 'closing_reading' => 90, 'reason' => 'Old dial',
        'meter' => ['meter_number' => 'M-2', 'measurement_unit' => 'm3', 'meter_factor' => 1, 'initial_reading' => 3], ...$overrides];
}

describe('placing a meter', function () {
    it('puts it in a flat and records it', function (bool $rowLevelSecurity) {
        // Arrange
        $userId = placeMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->postJson("{$this->url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 12.5]);

        // Assert
        $response->assertCreated()->assertJson(['data' => ['flat' => ['id' => $this->flatId, 'code' => 'A-1'],
            'valid_from' => '2026-06-01', 'valid_to' => null, 'opening_reading' => '12.500000']]);
        DB::statement('RESET ROLE');
        $event = DB::table('meter_events')->where('meter_id', $this->meterId)->sole();
        expect([$event->event_type, (int) $event->recorded_by, substr($event->event_at, 0, 16)])->toBe(['installed', $userId, '2026-05-31 18:00'])
            ->and(DB::table('meters')->where('id', $this->meterId)->value('installed_at'))->toBe('2026-06-01');
    })->with('meter placement layers');

    it('puts a main meter in the building itself', function () {
        // Arrange
        $url = meterWorkUrl($this->buildingId, TestRecords::meter($this->buildingId, ['meter_type' => 'main']));
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $inFlat = test()->postJson("{$url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 0]);
        $inBuilding = test()->postJson("{$url}/assignments", ['valid_from' => '2026-06-01', 'opening_reading' => 0]);

        // Assert
        $inFlat->assertUnprocessable()->assertJsonValidationErrors('flat_id');
        $inBuilding->assertCreated()->assertJsonPath('data.flat', null);
    });

    it('takes today in the building\'s timezone, not later', function (int $daysAhead, int $status) {
        // Arrange: 20:00 UTC is already tomorrow in Dhaka
        $this->travelTo(now()->addDay()->setTime(20, 0));
        $day = now()->addDays($daysAhead)->toDateString();
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => $day, 'opening_reading' => 0]);

        // Assert
        $response->assertStatus($status);
    })->with([[1, 201], [2, 422]]);

    it('refuses a flat with a meter', function () {
        // Arrange
        TestRecords::meterAssignment(TestRecords::meter($this->buildingId), $this->flatId, '2026-01-01');
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 0]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['flat_id' => __('metering.flat_has_meter')]);
    });

    it('refuses a flat of another building or a deleted one', function (bool $deleted) {
        // Arrange
        $flatId = TestRecords::flat($deleted ? $this->buildingId : TestRecords::building($this->organizationId));
        if ($deleted) {
            DB::table('flats')->where('id', $flatId)->delete();
        }
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/assignments", ['flat_id' => $flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 0]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['flat_id' => __('metering.flat_unknown')]);
    })->with(['another building' => [false], 'deleted' => [true]]);

    it('refuses a meter that is placed, or was on those days', function (array $placement) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, TestRecords::flat($this->buildingId), '2026-01-01', $placement);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 0]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('valid_from');
    })->with(['still' => [[]], 'on its last day' => [['valid_to' => '2026-06-01']]]);

    it('refuses a meter that is not active', function (string $status) {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update(['status' => $status]);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 0]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('meter');
    })->with(['inactive', 'faulty', 'removed', 'replaced']);
});

describe('ending a placement', function () {
    it('frees the meter and the flat from the next day', function () {
        // Arrange
        $assignmentId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['opening_reading' => 10]);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $end = test()->putJson("{$this->url}/assignments/{$assignmentId}/end", ['valid_to' => '2026-05-31', 'closing_reading' => 40]);
        $again = test()->postJson("{$this->url}/assignments", ['flat_id' => $this->flatId, 'valid_from' => '2026-06-01', 'opening_reading' => 40]);

        // Assert
        $end->assertOk()->assertJson(['data' => ['valid_to' => '2026-05-31', 'closing_reading' => '40.000000']]);
        $again->assertCreated();
    });

    it('happens once', function () {
        // Arrange
        $assignmentId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['valid_to' => '2026-05-31']);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/assignments/{$assignmentId}/end", ['valid_to' => '2026-06-01', 'closing_reading' => 40]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['valid_to' => __('metering.placement_ended')]);
    });

    it('needs a day and reading that fit', function (array $details, string $field) {
        // Arrange
        $assignmentId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-05-01', ['opening_reading' => 10]);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/assignments/{$assignmentId}/end", ['valid_to' => '2026-05-31', 'closing_reading' => 40, ...$details]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'before its first day' => [['valid_to' => '2026-04-30'], 'valid_to'],
        'in the future' => [['valid_to' => '2999-01-01'], 'valid_to'],
        'no reading' => [['closing_reading' => null], 'closing_reading'],
        'below the opening reading' => [['closing_reading' => 9], 'closing_reading'],
    ]);

    it('says which opening reading a lower one is below', function () {
        // Arrange
        $assignmentId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-05-01', ['opening_reading' => 10.5]);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/assignments/{$assignmentId}/end", ['valid_to' => '2026-05-31', 'closing_reading' => 9]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['closing_reading' => __('metering.reading_below_opening', ['reading' => '10.5'])]);
    });

    it('takes a lower reading of a meter that rolls over', function () {
        // Arrange
        $meterId = TestRecords::meter($this->buildingId, ['rollover_max' => 99999]);
        $assignmentId = TestRecords::meterAssignment($meterId, $this->flatId, '2026-05-01', ['opening_reading' => 99990]);
        $url = meterWorkUrl($this->buildingId, $meterId);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$url}/assignments/{$assignmentId}/end", ['valid_to' => '2026-05-31', 'closing_reading' => 5]);

        // Assert
        $response->assertOk()->assertJsonPath('data.closing_reading', '5.000000');
    });
});

describe('removing a meter', function () {
    it('ends its place, records it and is final', function (bool $rowLevelSecurity) {
        // Arrange
        $assignmentId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['opening_reading' => 10]);
        placeMetersAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/removal", ['removed_on' => '2026-06-10', 'closing_reading' => 55, 'reason' => 'Line closed']);
        $again = test()->putJson("{$this->url}/removal", ['removed_on' => '2026-06-10', 'closing_reading' => 55]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'removed')->assertJsonPath('data.placement', null);
        $again->assertUnprocessable()->assertJsonValidationErrors(['meter' => __('metering.meter_ended')]);
        DB::statement('RESET ROLE');
        $event = DB::table('meter_events')->where('meter_id', $this->meterId)->sole();
        expect([$event->event_type, $event->reading_at_event, $event->reason])->toBe(['removed', '55.000000', 'Line closed'])
            ->and(DB::table('meter_assignments')->where('id', $assignmentId)->value('valid_to'))->toBe('2026-06-10');
    })->with('meter placement layers');

    it('takes a meter that sits nowhere', function () {
        // Arrange
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/removal", ['removed_on' => '2026-06-10', 'closing_reading' => 0]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'removed');
    });

    it('needs the last reading, or a reason on a faulty meter', function (string $status, array $details, ?string $field) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01');
        if ($status !== 'active') {
            DB::table('meters')->where('id', $this->meterId)->update(['status' => $status]);
        }
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/removal", ['removed_on' => '2026-06-10', ...$details]);

        // Assert
        $field === null ? $response->assertOk() : $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'active, reason only' => ['active', ['reason' => 'Gone'], 'closing_reading'],
        'faulty, nothing' => ['faulty', [], 'reason'],
        'faulty, reason only' => ['faulty', ['reason' => 'Dial broken'], null],
    ]);
});

describe('replacing a meter', function () {
    it('puts the new one in the same flat from that day', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['opening_reading' => 10]);
        placeMetersAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->postJson("{$this->url}/replacement", replacementDetails());

        // Assert
        $response->assertCreated()->assertJson(['data' => ['meter_number' => 'M-2', 'meter_type' => 'sub_meter', 'status' => 'active',
            'installed_at' => '2026-06-01', 'placement' => ['valid_from' => '2026-06-01', 'flat' => ['code' => 'A-1']]]]);
        DB::statement('RESET ROLE');
        $old = DB::table('meter_assignments')->where('meter_id', $this->meterId)->sole();
        expect([$old->valid_to, $old->closing_reading])->toBe(['2026-05-31', '90.000000'])
            ->and(DB::table('meters')->where('id', $this->meterId)->value('status'))->toBe('replaced')
            ->and(DB::table('meter_events')->orderBy('id')->pluck('event_type')->all())->toBe(['replaced', 'installed'])
            ->and(DB::table('meter_assignments')->where('meter_id', $response->json('data.id'))->value('opening_reading'))->toBe('3.000000');
    })->with('meter placement layers');

    it('changes nothing when it is refused', function (array $details, string $field) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-05-10', ['opening_reading' => 10]);
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/replacement", replacementDetails($details));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        DB::statement('RESET ROLE');
        expect(DB::table('meters')->where('building_id', $this->buildingId)->pluck('status')->all())->toBe(['active'])
            ->and(DB::table('meter_events')->count())->toBe(0);
    })->with([
        'on its first day' => [['replaced_on' => '2026-05-10'], 'replaced_on'],
        'no last reading' => [['closing_reading' => null], 'closing_reading'],
        'a number already taken' => [['meter' => ['meter_number' => 'M-1', 'measurement_unit' => 'm3', 'meter_factor' => 1, 'initial_reading' => 0]], 'meter.meter_number'],
        'no new meter' => [['meter' => null], 'meter'],
    ]);

    it('needs a place and an active type', function (bool $placed) {
        // Arrange
        if ($placed) {
            TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01');
            DB::table('meter_type_catalog')->where('code', 'sub_meter')->update(['status' => 'inactive', 'is_active' => false]);
        }
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson("{$this->url}/replacement", replacementDetails());

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['meter' => __($placed ? 'metering.meter_type_inactive' : 'metering.meter_not_placed')]);
    })->with(['no place' => [false], 'a type switched off' => [true]]);
});

describe('the history of a meter', function () {
    it('shows its places and events, newest first, to a reader', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['valid_to' => '2026-03-31']);
        TestRecords::meterAssignment($this->meterId, null, '2026-04-01');
        foreach (['installed' => '2026-01-01', 'verified' => '2026-02-01'] as $type => $day) {
            DB::table('meter_events')->insert(['meter_id' => $this->meterId, 'event_type' => $type, 'event_at' => $day]);
        }
        placeMetersAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->url}/history");

        // Assert
        $response->assertOk()->assertJsonPath('data.placements.*.valid_from', ['2026-04-01', '2026-01-01'])
            ->assertJsonPath('data.placements.0.flat', null)->assertJsonPath('data.placements.1.flat.code', 'A-1')
            ->assertJsonPath('data.events.*.event_type', ['verified', 'installed']);
    })->with('meter placement layers');
});

describe('work on a meter', function () {
    it('is not found without meter.manage there', function (string $role, bool $sameOrganization, bool $rowLevelSecurity) {
        // Arrange
        $assignmentId = TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01');
        placeMetersAs($role, $sameOrganization ? $this->organizationId : TestRecords::organization(),
            $sameOrganization ? $this->buildingId : null, $rowLevelSecurity);

        // Act
        $answers = [
            test()->postJson("{$this->url}/assignments", [])->status(),
            test()->putJson("{$this->url}/assignments/{$assignmentId}/end", [])->status(),
            test()->putJson("{$this->url}/removal", [])->status(),
            test()->postJson("{$this->url}/replacement", [])->status(),
            test()->getJson("{$this->url}/history")->status(),
        ];

        // Assert
        expect($answers)->toBe([404, 404, 404, 404, $sameOrganization ? 200 : 404]);
    })->with(['a caretaker' => ['building.caretaker', true], 'another organization' => ['organization.admin', false]])->with('meter placement layers');

    it('does not find a placement of another meter', function () {
        // Arrange
        $otherId = TestRecords::meterAssignment(TestRecords::meter($this->buildingId), $this->flatId, '2026-01-01');
        placeMetersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/assignments/{$otherId}/end", ['valid_to' => '2026-05-31', 'closing_reading' => 40]);

        // Assert
        $response->assertNotFound();
    });
});
