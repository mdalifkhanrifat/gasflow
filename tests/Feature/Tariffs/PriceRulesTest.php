<?php

/**
 * Phase 8A-1 (design V7.61): rates, charges and billing schedules are written
 * only by the organization that collects them, and what is approved stays.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestRecords;

/** @param  array<string, mixed>  $overrides */
function rateRow(BillingWorld $world, array $overrides = []): array
{
    return [
        'building_id' => $world->buildingId, 'vendor_organization_id' => $world->vendorId, 'building_vendor_assignment_id' => $world->assignmentId,
        'tariff_code' => 'GAS', 'version_no' => 1, 'name' => 'Gas', 'unit' => 'm3', 'rate' => 50, 'effective_from' => '2026-01-01', ...$overrides,
    ];
}

/** @param  array<string, mixed>  $overrides */
function chargeRow(BillingWorld $world, array $overrides = []): array
{
    return [
        'building_id' => $world->buildingId, 'organization_id' => $world->vendorId, 'billing_mode' => 'authorized_meter_billing',
        'charge_code' => 'SERVICE', 'name' => 'Service', 'calculation_type' => 'fixed_per_invoice', 'amount' => 100, 'effective_from' => '2026-01-01', ...$overrides,
    ];
}

/** @param  array<string, mixed>  $overrides */
function scheduleRow(BillingWorld $world, array $overrides = []): array
{
    return ['building_id' => $world->buildingId, 'billing_mode' => 'authorized_meter_billing', 'effective_from' => '2026-01-01', 'frequency' => 'monthly', ...$overrides];
}

describe('a rate', function () {
    it('is refused from the owner of the building, whose vendor sets it', function () {
        // Arrange
        $world = new BillingWorld;
        $world->writeAs('organization.admin', $world->ownerId);

        // Act & Assert
        expect(fn () => DB::table('tariff_versions')->insert(rateRow($world)))->toThrow(QueryException::class, 'row-level security');
    });

    it('needs tariff.manage', function (?string $role) {
        // Arrange
        $world = new BillingWorld;
        $world->writeAs($role, $world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('tariff_versions')->insert(rateRow($world)))->toThrow(QueryException::class, 'needs permission tariff.manage');
    })->with(['a member without a role' => [null], 'gas vendor staff' => ['organization.vendor_staff'], 'caretaker' => ['building.caretaker']]);

    it('needs module.billing in the building', function () {
        // Arrange
        $world = new BillingWorld(['module.gas_supply']);
        $world->writeAs('organization.admin', $world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('tariff_versions')->insert(rateRow($world)))->toThrow(QueryException::class, 'has no module.billing in its subscription');
    });

    it('says who approved it and when', function () {
        // Arrange
        $world = new BillingWorld;
        $userId = $world->writeAs('organization.admin', $world->vendorId);
        DB::table('tariff_versions')->insert(rateRow($world));

        // Act
        DB::table('tariff_versions')->where('building_id', $world->buildingId)->update(['status' => 'approved']);

        // Assert
        $rate = DB::table('tariff_versions')->where('building_id', $world->buildingId)->first();
        expect($rate->approved_by)->toBe($userId)->and($rate->approved_at)->not->toBeNull();
    });

    it('is not approved in the name of another', function () {
        // Arrange
        $world = new BillingWorld;
        $otherId = TestRecords::user();
        $world->writeAs('organization.admin', $world->vendorId);
        DB::table('tariff_versions')->insert(rateRow($world));

        // Act & Assert
        expect(fn () => DB::table('tariff_versions')->where('building_id', $world->buildingId)->update(['status' => 'approved', 'approved_by' => $otherId]))
            ->toThrow(QueryException::class);
    });

    it('stays in its building, also as a draft', function () {
        // Arrange
        $world = new BillingWorld;
        $id = TestRecords::tariffVersion($world->assignmentId);

        // Act & Assert
        expect(fn () => DB::table('tariff_versions')->where('id', $id)->update(['building_id' => TestRecords::building()]))
            ->toThrow(QueryException::class, 'building_id');
    });

    it('keeps its vendor assignment from being cancelled until it is retired', function () {
        // Arrange
        $world = new BillingWorld;
        $id = TestRecords::approvedTariffVersion($world->assignmentId);
        $cancel = fn () => DB::transaction(fn () => DB::table('building_vendor_assignments')->where('id', $world->assignmentId)->update(['status' => 'cancelled']));

        // Act & Assert
        expect($cancel)->toThrow(QueryException::class, 'tariff_versions');
        DB::table('tariff_versions')->where('id', $id)->update(['status' => 'retired']);
        expect($cancel())->toBe(1);
    });
});

describe('a charge', function () {
    it('names an organization that collects its stream', function (string $organization, string $mode, bool $accepted) {
        // Arrange
        $world = new BillingWorld;
        $row = chargeRow($world, ['organization_id' => $world->{$organization}, 'billing_mode' => $mode]);
        $insert = fn () => DB::table('building_charge_rules')->insert($row);

        // Act & Assert
        $accepted
            ? expect($insert())->toBeTrue()
            : expect($insert)->toThrow(QueryException::class, 'does not collect');
    })->with([
        'the vendor bills its customers' => ['vendorId', 'authorized_meter_billing', true],
        'the owner shares the cost' => ['ownerId', 'internal_cost_allocation', true],
        'the owner does not bill as the vendor' => ['ownerId', 'authorized_meter_billing', false],
        'the vendor does not share the owner\'s cost' => ['vendorId', 'internal_cost_allocation', false],
    ]);

    it('is refused from a vendor that no longer supplies the building', function () {
        // Arrange
        $world = new BillingWorld;
        DB::table('building_vendor_assignments')->where('id', $world->assignmentId)->update(['status' => 'ended', 'valid_to' => now()->subDays(3)->toDateString()]);

        // Act & Assert
        expect(fn () => DB::table('building_charge_rules')->insert(chargeRow($world)))->toThrow(QueryException::class, 'does not collect');
    });

    it('is not written in the name of the vendor by the owner', function () {
        // Arrange
        $world = new BillingWorld;
        $world->writeAs('organization.admin', $world->ownerId);

        // Act & Assert
        expect(fn () => DB::table('building_charge_rules')->insert(chargeRow($world)))->toThrow(QueryException::class, 'row-level security');
    });

    it('of the vendor is read by the owner, the owner\'s not by the vendor', function (string $reader, array $codes) {
        // Arrange
        $world = new BillingWorld;
        DB::table('building_charge_rules')->insert(chargeRow($world, ['charge_code' => 'VENDORS']));
        TestRecords::chargeRule($world->buildingId, overrides: ['charge_code' => 'OWNERS']);

        // Act
        $world->writeAs('organization.admin', $world->{$reader});
        $seen = DB::table('building_charge_rules')->where('building_id', $world->buildingId)->orderBy('charge_code')->pluck('charge_code')->all();

        // Assert
        expect($seen)->toBe($codes);
    })->with(['the owner' => ['ownerId', ['OWNERS', 'VENDORS']], 'the vendor' => ['vendorId', ['VENDORS']]]);

    it('starts as a draft', function () {
        // Arrange
        $world = new BillingWorld;

        // Act & Assert
        expect(fn () => DB::table('building_charge_rules')->insert(chargeRow($world, ['status' => 'active'])))
            ->toThrow(QueryException::class, 'not an initial status');
    });

    it('keeps its price once active', function (array $change) {
        // Arrange
        $id = TestRecords::chargeRule();

        // Act & Assert
        expect(fn () => DB::table('building_charge_rules')->where('id', $id)->update($change))->toThrow(QueryException::class, array_key_first($change));
    })->with([[['amount' => 900]], [['calculation_type' => 'percentage']], [['effective_from' => '2026-02-01']], [['charge_code' => 'OTHER']]]);

    it('still gets a last day while active, not once retired', function () {
        // Arrange
        $id = TestRecords::chargeRule();
        $end = fn (string $day) => DB::table('building_charge_rules')->where('id', $id)->update(['effective_to' => $day]);

        // Act & Assert
        expect($end('2026-06-30'))->toBe(1);
        DB::table('building_charge_rules')->where('id', $id)->update(['status' => 'retired']);
        expect(fn () => $end('2026-07-31'))->toThrow(QueryException::class, 'effective_to');
    });

    it('does not come back once retired', function () {
        // Arrange
        $id = TestRecords::chargeRule(overrides: ['status' => 'retired']);

        // Act & Assert
        expect(fn () => DB::table('building_charge_rules')->where('id', $id)->update(['status' => 'active']))->toThrow(QueryException::class);
    });
});

describe('a billing schedule', function () {
    it('is written by who collects its stream', function (string $organization, string $mode, bool $accepted) {
        // Arrange
        $world = new BillingWorld;
        $world->writeAs('organization.admin', $world->{$organization});
        $insert = fn () => DB::table('building_billing_settings')->insert(scheduleRow($world, ['billing_mode' => $mode]));

        // Act & Assert
        $accepted
            ? expect($insert())->toBeTrue()
            : expect($insert)->toThrow(QueryException::class, 'does not collect');
    })->with([
        ['vendorId', 'authorized_meter_billing', true], ['ownerId', 'internal_cost_allocation', true],
        ['ownerId', 'authorized_meter_billing', false], ['vendorId', 'internal_cost_allocation', false],
    ]);

    it('needs tariff.approve, as it has no draft', function () {
        // Arrange
        $world = new BillingWorld;
        $world->writeAs('building.manager', $world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('building_billing_settings')->insert(scheduleRow($world)))->toThrow(QueryException::class, 'needs permission tariff.approve');
    });
});
