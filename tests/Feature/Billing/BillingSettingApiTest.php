<?php

/**
 * How often a building's gas vendor bills it (Phase 8A-1, V7.22, V7.61).
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->url = $this->world->url.'/billing-settings';
});

dataset('schedule layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** @param  array<string, mixed>  $overrides */
function schedule(array $overrides = []): array
{
    return ['effective_from' => '2026-01-01', 'frequency' => 'monthly', 'cycle_start_day' => 1, 'due_after_days' => 15, ...$overrides];
}

describe('deciding the schedule', function () {
    it('adds it for the vendor\'s bills', function (array $details, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, schedule($details));

        // Assert
        $response->assertCreated()->assertJson(['data' => [...schedule(), 'second_start_day' => null, ...$details]]);
        expect(DB::table('building_billing_settings')->where('id', $response->json('data.id'))->value('billing_mode'))->toBe('authorized_meter_billing');
    })->with(['monthly' => [[]], 'twice a month' => [['frequency' => 'semi_monthly', 'second_start_day' => 16]]])->with('schedule layers');

    it('is not found for a manager or the owner', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->postJson($this->url, schedule())->assertNotFound();
    })->with([['building.manager', 'vendorId'], ['organization.admin', 'ownerId']])->with('schedule layers');

    it('refuses a wrong one', function (array $wrong, string $field) {
        // Arrange
        TestRecords::billingSetting($this->world->buildingId, '2026-05-01');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->postJson($this->url, schedule($wrong))->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a day with a schedule' => [['effective_from' => '2026-05-01'], 'effective_from'],
        'twice a month without the second day' => [['frequency' => 'semi_monthly'], 'second_start_day'],
        'a second day once a month' => [['second_start_day' => 16], 'second_start_day'],
        'a second day before the first' => [['frequency' => 'semi_monthly', 'cycle_start_day' => 10, 'second_start_day' => 5], 'second_start_day'],
    ]);

    it('leaves the days that are billed alone', function () {
        // Arrange
        TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 10));
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->postJson($this->url, schedule(['effective_from' => '2026-10-31']))->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        test()->postJson($this->url, schedule(['effective_from' => '2026-11-01']))->assertCreated();
    });
});

describe('removing a schedule', function () {
    it('takes it away while nothing was billed under it', function (bool $rowLevelSecurity) {
        // Arrange
        $id = TestRecords::billingSetting($this->world->buildingId);
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act & Assert
        test()->deleteJson("{$this->url}/{$id}")->assertNoContent();
        test()->getJson($this->url)->assertOk()->assertJsonCount(0, 'data');
    })->with('schedule layers');

    it('is refused once bills were made', function () {
        // Arrange
        TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 10));
        $id = DB::table('building_billing_settings')->where('building_id', $this->world->buildingId)->value('id');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->deleteJson("{$this->url}/{$id}")->assertUnprocessable()->assertJsonValidationErrors('setting');
    });
});

describe('reading the schedule', function () {
    it('shows the vendor\'s, not the owner\'s own stream', function (string $organization, bool $decides, bool $rowLevelSecurity) {
        // Arrange
        $vendors = TestRecords::billingSetting($this->world->buildingId);
        TestRecords::billingSetting($this->world->buildingId, overrides: ['billing_mode' => 'internal_cost_allocation']);
        $this->world->signIn('organization.admin', $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->getJson($this->url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $vendors)->assertJsonPath('meta.decides', $decides);
    })->with([['ownerId', false], ['vendorId', true]])->with('schedule layers');
});
