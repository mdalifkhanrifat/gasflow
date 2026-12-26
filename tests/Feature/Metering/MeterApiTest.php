<?php

/**
 * The meters of a building (D80-7C, V7.54): a holder of meter.view in the
 * building lists them; meter.manage adds, changes and deletes them, in a
 * building the organization owns or manages under a building_manager grant.
 * Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId);
    $this->flatId = TestRecords::flat($this->buildingId, ['code' => 'A-1']);
    $this->meterId = TestRecords::meter($this->buildingId, ['meter_number' => 'M-1', 'serial_number' => 'SN-9']);
    $this->url = metersUrl($this->buildingId);
});

dataset('meter layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

function metersUrl(int $buildingId): string
{
    return '/api/v1/buildings/'.DB::table('buildings')->where('id', $buildingId)->value('public_id').'/meters';
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnMeterRegistryAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): User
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

    return $user;
}

/** @return array<string, mixed> */
function meterDetails(array $overrides = []): array
{
    return ['meter_number' => 'M-2', 'measurement_unit' => 'm3', 'meter_factor' => 1, 'initial_reading' => 0, ...$overrides];
}

describe('the meters of a building', function () {
    it('are listed by number with their flat, without deleted ones and other buildings\' ones', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01');
        TestRecords::meter($this->buildingId, ['meter_number' => 'M-0']);
        DB::table('meters')->where('id', TestRecords::meter($this->buildingId))->delete();
        TestRecords::meter(TestRecords::building($this->organizationId));
        workOnMeterRegistryAs('organization.vendor_staff', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.*.meter_number', ['M-0', 'M-1'])->assertJsonPath('data.0.placement', null)
            ->assertJsonPath('data.1.placement.flat', ['id' => $this->flatId, 'code' => 'A-1'])
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.manages', false);
    })->with('meter layers');

    it('show where they sit now, not where they sat', function () {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['valid_to' => '2026-02-01']);
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.placement', null);
    });

    it('are found by number, serial number, flat, type and status', function (string $query, array $numbers) {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01');
        $mainId = TestRecords::meter($this->buildingId, ['meter_number' => 'X-7', 'meter_type' => 'main']);
        DB::table('meters')->where('id', $mainId)->update(['status' => 'faulty']);
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson("{$this->url}?{$query}");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.meter_number', $numbers);
    })->with([
        ['search=x-7', ['X-7']], ['search=sn-9', ['M-1']], ['search=a-1', ['M-1']],
        ['filter[meter_type]=main', ['X-7']], ['filter[status]=faulty', ['X-7']], ['sort=-meter_number', ['X-7', 'M-1']],
    ]);

    it('are shown to a caretaker of the building only', function (bool $rowLevelSecurity) {
        // Arrange
        $otherUrl = metersUrl(TestRecords::building($this->organizationId));
        workOnMeterRegistryAs('building.caretaker', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $answers = [test()->getJson($this->url)->status(), test()->getJson($otherUrl)->status(), test()->postJson($this->url, meterDetails())->status()];

        // Assert
        expect($answers)->toBe([200, 404, 404]);
    })->with('meter layers');

    it('are not found by another organization', function (bool $rowLevelSecurity) {
        // Arrange
        workOnMeterRegistryAs('organization.admin', TestRecords::organization(), rowLevelSecurity: $rowLevelSecurity);

        // Act
        $answers = [test()->getJson($this->url)->status(), test()->putJson("{$this->url}/{$this->meterId}", meterDetails())->status(),
            test()->deleteJson("{$this->url}/{$this->meterId}")->status()];

        // Assert
        expect($answers)->toBe([404, 404, 404]);
    })->with('meter layers');
});

describe('a meter', function () {
    it('is added by the manager of the building', function () {
        // Arrange
        workOnMeterRegistryAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->postJson($this->url, meterDetails(['meter_type' => 'sub_meter', 'initial_reading' => 12.5]));

        // Assert
        $response->assertCreated()->assertJson(['data' => ['meter_number' => 'M-2', 'meter_type' => 'sub_meter', 'meter_factor' => '1.000000',
            'initial_reading' => '12.500000', 'status' => 'active', 'placement' => null]]);
    });

    it('needs its details', function (array $details, string $field) {
        // Arrange
        DB::table('meter_type_catalog')->where('code', 'common_area')->update(['status' => 'inactive', 'is_active' => false]);
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, meterDetails(['meter_type' => 'sub_meter', ...$details]));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a number of the building not taken yet' => [['meter_number' => 'M-1'], 'meter_number'],
        'a known type' => [['meter_type' => 'steam'], 'meter_type'],
        'an active type' => [['meter_type' => 'common_area'], 'meter_type'],
        'a known unit' => [['measurement_unit' => 'litre'], 'measurement_unit'],
        'a factor above zero' => [['meter_factor' => 0], 'meter_factor'],
        'a reading from zero' => [['initial_reading' => -1], 'initial_reading'],
        'a rollover above its first reading' => [['initial_reading' => 50, 'rollover_max' => 40], 'rollover_max'],
    ]);

    it('is changed before it is used', function () {
        // Arrange
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->meterId}", meterDetails(['meter_number' => 'M-1', 'meter_factor' => 1.5]));

        // Assert
        $response->assertOk()->assertJson(['data' => ['meter_number' => 'M-1', 'meter_factor' => '1.500000', 'serial_number' => 'SN-9']]);
    });

    it('never changes its type', function () {
        // Arrange
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->meterId}", meterDetails(['meter_type' => 'main']));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('meter_type');
    });

    it('measures the same once it was placed or read', function (string $use) {
        // Arrange
        $use === 'placed'
            ? TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01', ['valid_to' => '2026-01-31'])
            : TestRecords::meterReading(TestRecords::readingPeriod($this->buildingId), $this->meterId);
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->meterId}", meterDetails(['meter_factor' => 2, 'initial_reading' => 5, 'rollover_max' => 999]));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['meter_factor', 'initial_reading', 'rollover_max'])
            ->assertJsonMissingValidationErrors('measurement_unit');
    })->with(['placed', 'read']);

    it('still changes its number once it was placed', function () {
        // Arrange
        TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01');
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->meterId}", meterDetails(['meter_number' => 'M-9']));

        // Assert
        $response->assertOk()->assertJsonPath('data.meter_number', 'M-9')->assertJsonPath('data.placement.flat.code', 'A-1');
    });

    it('moves to another status', function (string $status) {
        // Arrange
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->meterId}/status", ['status' => $status]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', $status);
    })->with(['inactive', 'faulty']);

    it('refuses a status it cannot move to', function (string $from, string $to) {
        // Arrange
        DB::table('meters')->where('id', $this->meterId)->update(['status' => $from]);
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->meterId}/status", ['status' => $to]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('status');
    })->with([['removed', 'active'], ['inactive', 'faulty'], ['active', 'removed'], ['active', 'replaced']]);

    it('is deleted into the recycle bin', function () {
        // Arrange
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        test()->deleteJson("{$this->url}/{$this->meterId}")->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('meters')->where('id', $this->meterId)->value('is_deleted'))->toBeTrue();
    });

    it('is not deleted while placed or once read', function (string $use, string $message) {
        // Arrange
        $use === 'placed'
            ? TestRecords::meterAssignment($this->meterId, $this->flatId, '2026-01-01')
            : TestRecords::meterReading(TestRecords::readingPeriod($this->buildingId), $this->meterId);
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson("{$this->url}/{$this->meterId}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['meter' => __($message)]);
    })->with([['placed', 'metering.meter_is_placed'], ['read', 'metering.meter_has_readings']]);

    it('of another building is not found', function () {
        // Arrange
        $otherMeterId = TestRecords::meter(TestRecords::building($this->organizationId));
        workOnMeterRegistryAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$otherMeterId}", meterDetails());

        // Assert
        $response->assertNotFound();
    });
});

describe('meters under a grant', function () {
    it('are written by a building manager\'s organization, only read by any other', function (string $accessRole, int $status, bool $manages) {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => $accessRole]);
        workOnMeterRegistryAs('organization.admin', $granteeId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->postJson($this->url, meterDetails(['meter_type' => 'sub_meter']));

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', $manages);
        $write->assertStatus($status);
    })->with(['building manager' => ['building_manager', 201, true], 'gas vendor' => ['gas_vendor', 404, false]]);
});
