<?php

/**
 * The gas rates of a building (Phase 8A-1, V7.61): drafted by its gas vendor,
 * approved by the vendor's administrator, read by the building's owner. Under
 * row-level security and by the application alone.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->url = $this->world->url.'/tariffs';
});

dataset('price layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** @param  array<string, mixed>  $overrides */
function rate(array $overrides = []): array
{
    return ['name' => 'Domestic gas', 'unit' => 'm3', 'rate' => '52.5', 'effective_from' => '2026-01-01', 'approval_reference' => 'BERC-12', ...$overrides];
}

/** An approved rate of the world's vendor from the day on. */
function approvedRate(BillingWorld $world, string $from, int $rate = 50): int
{
    $id = TestRecords::tariffVersion($world->assignmentId, $from, ['tariff_code' => 'GAS', 'rate' => $rate]);
    DB::table('tariff_versions')->where('id', $id)->update(['status' => 'approved']);

    return $id;
}

describe('drafting a rate', function () {
    it('makes the next version', function (string $role, bool $rowLevelSecurity) {
        // Arrange
        approvedRate($this->world, '2026-01-01');
        $this->world->signIn($role, $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, rate(['effective_from' => '2026-06-01']));

        // Assert
        $response->assertCreated()->assertJson(['data' => [
            'version_no' => 2, 'name' => 'Domestic gas', 'unit' => 'm3', 'rate' => '52.500000', 'currency' => 'BDT', 'effective_from' => '2026-06-01',
            'effective_to' => null, 'approval_reference' => 'BERC-12', 'status' => 'draft', 'approved_by' => null, 'approved_at' => null,
        ]]);
    })->with(['organization.admin', 'building.manager'])->with('price layers');

    it('is not found for anyone else', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->postJson($this->url, rate())->assertNotFound();
    })->with([
        'vendor staff' => ['organization.vendor_staff', 'vendorId'], 'a caretaker' => ['building.caretaker', 'vendorId'],
        'the owner of the building' => ['organization.admin', 'ownerId'],
    ])->with('price layers');

    it('is not found without module.billing', function () {
        // Arrange
        $world = new BillingWorld(['module.gas_supply']);
        $world->signIn('organization.admin', $world->vendorId);

        // Act & Assert
        test()->postJson($world->url.'/tariffs', rate())->assertNotFound();
    });

    it('refuses what could not price a reading', function (array $wrong, string $field) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->postJson($this->url, rate($wrong))->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a unit nobody measures in' => [['unit' => 'banana'], 'unit'], 'no price' => [['rate' => 0], 'rate'],
        'a day before the vendor came' => [['effective_from' => '2025-12-31'], 'effective_from'],
    ]);
});

describe('changing a rate', function () {
    it('is possible while it is a draft', function (bool $rowLevelSecurity) {
        // Arrange
        $id = TestRecords::tariffVersion($this->world->assignmentId, overrides: ['tariff_code' => 'GAS']);
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}", rate(['rate' => '61']))->assertOk()->assertJsonPath('data.rate', '61.000000');
    })->with('price layers');

    it('is refused once it is approved', function () {
        // Arrange
        $id = approvedRate($this->world, '2026-01-01');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}", rate())->assertUnprocessable()->assertJsonValidationErrors('tariff');
    });
});

describe('approving a rate', function () {
    it('ends the one before it the day before', function (bool $rowLevelSecurity) {
        // Arrange
        $before = approvedRate($this->world, '2026-01-01');
        $next = TestRecords::tariffVersion($this->world->assignmentId, '2026-06-01', ['tariff_code' => 'GAS']);
        $user = $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$next}/status", ['status' => 'approved']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approved_by.id', $user->public_id);
        expect(DB::table('tariff_versions')->where('id', $before)->value('effective_to'))->toBe('2026-05-31');
    })->with('price layers');

    it('leaves one price for every day', function () {
        // Arrange
        approvedRate($this->world, '2026-01-01', 50);
        $next = TestRecords::tariffVersion($this->world->assignmentId, '2026-06-11', ['tariff_code' => 'GAS', 'rate' => 60]);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        test()->putJson("{$this->url}/{$next}/status", ['status' => 'approved'])->assertOk();

        // Assert
        $segments = DB::select("select segment_from, segment_to, rate::int as rate from tariff_rate_segments(?, 'GAS', null, '2026-06-01', '2026-06-30')", [$this->world->buildingId]);
        expect(array_map(fn (object $row): array => [$row->segment_from, $row->segment_to, $row->rate], $segments))
            ->toBe([['2026-06-01', '2026-06-10', 50], ['2026-06-11', '2026-06-30', 60]]);
    });

    it('is refused to a manager, who only drafts', function (bool $rowLevelSecurity) {
        // Arrange
        $id = TestRecords::tariffVersion($this->world->assignmentId, overrides: ['tariff_code' => 'GAS']);
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'approved'])->assertForbidden();
    })->with('price layers');

    it('is refused before a rate that is approved for later', function (string $laterFrom) {
        // Arrange
        approvedRate($this->world, $laterFrom);
        $id = TestRecords::tariffVersion($this->world->assignmentId, '2026-03-01', ['tariff_code' => 'GAS']);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('status');
    })->with(['the same day' => ['2026-03-01'], 'later' => ['2026-06-01']]);
});

describe('withdrawing a rate', function () {
    it('needs a reason', function () {
        // Arrange
        $id = approvedRate($this->world, '2026-01-01');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act & Assert
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'retired'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'retired', 'reason' => 'Wrong price'])->assertOk()->assertJsonPath('data.status', 'retired');
    });
});

describe('reading the rates', function () {
    it('shows the owner every vendor\'s and says it writes none', function (bool $rowLevelSecurity) {
        // Arrange
        approvedRate($this->world, '2026-01-01');
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act & Assert
        test()->getJson($this->url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.manages', false)->assertJsonPath('meta.decides', false);
    })->with('price layers');

    it('shows a vendor only its own', function (bool $rowLevelSecurity) {
        // Arrange
        approvedRate($this->world, '2026-01-01');
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['status' => 'ended', 'valid_to' => '2026-06-30']);
        $newVendor = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $newVendor, ['access_role' => 'gas_vendor']);
        $assignment = TestRecords::vendorAssignment($this->world->buildingId, '2026-07-01', ['vendor_organization_id' => $newVendor]);
        $own = TestRecords::tariffVersion($assignment, '2026-07-01', ['tariff_code' => 'GAS']);
        $this->world->signIn('organization.admin', $newVendor, $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own)->assertJsonPath('meta.manages', true);
    })->with('price layers');

    it('is not found for a caretaker or a stranger', function (string $role, bool $stranger) {
        // Arrange
        $organization = $stranger ? TestRecords::organization() : $this->world->vendorId;
        $this->world->signIn($role, $organization);

        // Act & Assert
        test()->getJson($this->url)->assertNotFound();
    })->with([['building.caretaker', false], ['organization.admin', true]]);
});
