<?php

/**
 * What a gas vendor adds to its bills in a building (Phase 8A-1, V7.61):
 * drafted, started, replaced and ended.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->url = $this->world->url.'/charge-rules';
});

dataset('charge layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** @param  array<string, mixed>  $overrides */
function charge(array $overrides = []): array
{
    return ['charge_code' => 'service', 'name' => 'Service charge', 'calculation_type' => 'fixed_per_invoice', 'amount' => '150', 'effective_from' => '2026-01-01', ...$overrides];
}

/** A charge of the world's vendor. */
function vendorCharge(BillingWorld $world, string $from = '2026-01-01', string $status = 'active'): int
{
    return TestRecords::chargeRule($world->buildingId, $from, [
        'organization_id' => $world->vendorId, 'billing_mode' => 'authorized_meter_billing', 'status' => $status,
    ]);
}

describe('drafting a charge', function () {
    it('makes it the vendor\'s own', function (string $role, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn($role, $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, charge());

        // Assert
        $response->assertCreated()->assertJson(['data' => ['charge_code' => 'SERVICE', 'amount' => '150.000000', 'status' => 'draft', 'effective_to' => null]]);
        expect(DB::table('building_charge_rules')->where('id', $response->json('data.id'))->first(['organization_id', 'billing_mode']))
            ->toEqual((object) ['organization_id' => $this->world->vendorId, 'billing_mode' => 'authorized_meter_billing']);
    })->with(['organization.admin', 'building.manager'])->with('charge layers');

    it('is not found for the owner of the building', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act & Assert
        test()->postJson($this->url, charge())->assertNotFound();
    })->with('charge layers');

    it('refuses a wrong one', function (array $wrong, string $field) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->postJson($this->url, charge($wrong))->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'more than all of the gas' => [['calculation_type' => 'percentage', 'amount' => 101], 'amount'],
        'an unknown way to count' => [['calculation_type' => 'per_flat'], 'calculation_type'],
        'an end before the start' => [['effective_to' => '2025-12-31'], 'effective_to'],
        'a code with a space' => [['charge_code' => 'A B'], 'charge_code'],
    ]);

    it('changes until it starts', function () {
        // Arrange
        [$draft, $active] = [vendorCharge($this->world, status: 'draft'), vendorCharge($this->world)];
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$draft}", charge(['amount' => 200]))->assertOk()->assertJsonPath('data.amount', '200.000000');
        test()->putJson("{$this->url}/{$active}", charge())->assertUnprocessable()->assertJsonValidationErrors('charge');
    });
});

describe('starting a charge', function () {
    it('ends the one with its code the day before', function (bool $rowLevelSecurity) {
        // Arrange
        $before = vendorCharge($this->world);
        $next = vendorCharge($this->world, '2026-06-01', 'draft');
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$next}/status", ['status' => 'active']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active');
        expect(DB::table('building_charge_rules')->where('id', $before)->value('effective_to'))->toBe('2026-05-31');
    })->with('charge layers');

    it('leaves the owner\'s charge with the same code alone', function (bool $rowLevelSecurity) {
        // Arrange
        $owners = TestRecords::chargeRule($this->world->buildingId);
        $next = vendorCharge($this->world, '2026-06-01', 'draft');
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act
        test()->putJson("{$this->url}/{$next}/status", ['status' => 'active'])->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('building_charge_rules')->where('id', $owners)->value('effective_to'))->toBeNull();
    })->with('charge layers');

    it('is refused before one that is active for later', function () {
        // Arrange
        vendorCharge($this->world, '2026-06-01');
        $id = vendorCharge($this->world, '2026-03-01', 'draft');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'active'])->assertUnprocessable()->assertJsonValidationErrors('status');
    });

    it('is refused to a manager', function () {
        // Arrange
        $id = vendorCharge($this->world, status: 'draft');
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'active'])->assertForbidden();
    });
});

describe('the last day of a charge', function () {
    it('is set and cleared', function (bool $rowLevelSecurity) {
        // Arrange
        $id = vendorCharge($this->world);
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/last-day", ['effective_to' => '2026-08-31'])->assertOk()->assertJsonPath('data.effective_to', '2026-08-31');
        test()->putJson("{$this->url}/{$id}/last-day", ['effective_to' => null])->assertOk()->assertJsonPath('data.effective_to', null);
    })->with('charge layers');

    it('is refused where it cannot be', function (string $status, ?string $day) {
        // Arrange
        $id = vendorCharge($this->world, '2026-02-01', $status);
        $status === 'active' && DB::table('building_charge_rules')->where('id', $id)->update(['effective_to' => '2026-05-31']);
        vendorCharge($this->world, '2026-06-01');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/last-day", ['effective_to' => $day])->assertUnprocessable()->assertJsonValidationErrors('effective_to');
    })->with([
        'on a draft' => ['draft', '2026-03-31'], 'before its first day' => ['active', '2026-01-31'],
        'into the next one' => ['active', '2026-06-01'], 'open again under the next one' => ['active', null],
    ]);

    it('is not found for a manager', function () {
        // Arrange
        $id = vendorCharge($this->world);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/last-day", ['effective_to' => '2026-08-31'])->assertNotFound();
    });
});

describe('reading the charges', function () {
    it('shows the owner both streams, the vendor only its own', function (string $organization, int $count, bool $rowLevelSecurity) {
        // Arrange
        vendorCharge($this->world);
        TestRecords::chargeRule($this->world->buildingId);
        $this->world->signIn('organization.admin', $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->getJson($this->url)->assertOk()->assertJsonCount($count, 'data');
    })->with([['ownerId', 2], ['vendorId', 1]])->with('charge layers');
});
