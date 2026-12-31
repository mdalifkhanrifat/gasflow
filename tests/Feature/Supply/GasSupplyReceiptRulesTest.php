<?php

/**
 * Phase 7G-2 (design V7.58): who writes and sees the gas a vendor bought for
 * a building, and what a receipt says about its day and its recorder.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * A vendor that supplies a building of another organization, through a gas
 * vendor grant, on a plan with the given features.
 *
 * @param  list<string>  $features
 * @return array{owner: int, vendor: int, building: int, assignment: int}
 */
function supplyWorld(array $features = ['module.gas_supply']): array
{
    [$ownerId, $vendorId] = [TestRecords::organization(), TestRecords::organization()];
    $buildingId = TestRecords::building($ownerId);
    TestRecords::accessGrant($buildingId, $vendorId, ['access_role' => 'gas_vendor']);
    TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => TestRecords::activePlanVersion(features: $features)]);

    return [
        'owner' => $ownerId, 'vendor' => $vendorId, 'building' => $buildingId,
        'assignment' => TestRecords::vendorAssignment($buildingId, '2026-01-01', ['vendor_organization_id' => $vendorId]),
    ];
}

/** A new user with the role (none: a plain member) in the organization, as the runtime role. */
function workOnSupplyAs(?string $role, int $organizationId, int $buildingId): int
{
    $userId = TestRecords::user();
    $membershipId = TestRecords::membership($organizationId, $userId);
    match (true) {
        $role === null => null,
        str_starts_with($role, 'building.') => TestRecords::buildingRole($membershipId, $buildingId, $role),
        default => TestRecords::membershipRole($membershipId, $role),
    };
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
    useAppRole();

    return $userId;
}

/** @param  array<string, mixed>  $overrides */
function supplyRow(array $world, array $overrides = []): array
{
    return [
        'building_id' => $world['building'], 'vendor_organization_id' => $world['vendor'], 'building_vendor_assignment_id' => $world['assignment'],
        'supply_no' => 'GS-1', 'upstream_supplier_name' => 'Titas Gas', 'supply_date' => '2026-10-05',
        'quantity' => 1000, 'unit_cost' => 40, 'total_cost' => 40000,
        ...$overrides,
    ];
}

describe('writing a receipt', function () {
    it('is for those who record the gas of the vendor', function (string $role) {
        // Arrange
        $world = supplyWorld();
        $userId = workOnSupplyAs($role, $world['vendor'], $world['building']);

        // Act
        DB::table('gas_supply_receipts')->insert(supplyRow($world));
        DB::table('gas_supply_receipts')->where('supply_no', 'GS-1')->update(['status' => 'recorded']);

        // Assert
        expect(DB::table('gas_supply_receipts')->value('recorded_by'))->toBe($userId);
    })->with(['organization.admin', 'building.manager']);

    it('needs gas_supply.record', function (?string $role) {
        // Arrange
        $world = supplyWorld();
        workOnSupplyAs($role, $world['vendor'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('gas_supply_receipts')->insert(supplyRow($world)))
            ->toThrow(QueryException::class, 'needs permission gas_supply.record');
    })->with(['a member without a role' => [null], 'gas vendor staff' => ['organization.vendor_staff'], 'caretaker' => ['building.caretaker']]);

    it('needs module.gas_supply in the building', function () {
        // Arrange
        $world = supplyWorld(['module.billing']);
        workOnSupplyAs('organization.admin', $world['vendor'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('gas_supply_receipts')->insert(supplyRow($world)))
            ->toThrow(QueryException::class, 'has no module.gas_supply in its subscription');
    });

    it('is not for the owner of the building', function () {
        // Arrange
        $world = supplyWorld();
        workOnSupplyAs('organization.admin', $world['owner'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('gas_supply_receipts')->insert(supplyRow($world)))
            ->toThrow(QueryException::class, 'violates row-level security policy');
    });
});

describe('seeing a receipt', function () {
    it('is only for its vendor organization', function (string $organization, int $seen) {
        // Arrange
        $world = supplyWorld();
        TestRecords::gasSupplyReceipt($world['assignment']);
        workOnSupplyAs('organization.admin', $world[$organization], $world['building']);

        // Act
        $count = DB::table('gas_supply_receipts')->count();

        // Assert
        expect([DB::table('buildings')->where('id', $world['building'])->count(), $count])->toBe([1, $seen]);
    })->with(['the vendor' => ['vendor', 1], 'the owner of the building' => ['owner', 0]]);
});

describe('the day of a receipt', function () {
    it('is not after today in the building', function () {
        // Arrange
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();

        // Act & Assert
        expect(fn () => TestRecords::gasSupplyReceipt(overrides: ['supply_date' => $tomorrow]))
            ->toThrow(QueryException::class, 'is in the future');
    });

    it('may be today in the building', function () {
        // Arrange
        $today = now('Asia/Dhaka')->toDateString();

        // Act
        $id = TestRecords::gasSupplyReceipt(overrides: ['supply_date' => $today]);

        // Assert
        expect(DB::table('gas_supply_receipts')->where('id', $id)->value('supply_date'))->toBe($today);
    });
});

describe('the recorder of a receipt', function () {
    it('is nobody else', function () {
        // Arrange
        $id = TestRecords::gasSupplyReceipt();
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => TestRecords::user()]);

        // Act & Assert
        expect(fn () => DB::table('gas_supply_receipts')->where('id', $id)->update(['status' => 'recorded', 'recorded_by' => $otherId]))
            ->toThrow(QueryException::class, 'recorded_by must be the current user');
    });

    it('stays once it is recorded', function () {
        // Arrange
        $id = TestRecords::gasSupplyReceipt();
        setDatabaseContext(['user_id' => TestRecords::user()]);
        DB::table('gas_supply_receipts')->where('id', $id)->update(['status' => 'recorded']);

        // Act & Assert
        expect(fn () => DB::table('gas_supply_receipts')->where('id', $id)->update(['recorded_by' => null]))
            ->toThrow(QueryException::class, 'recorded_by can no longer change');
    });
});

describe('a vendor assignment with receipts', function () {
    it('is not cancelled by an owner who does not see them', function () {
        // Arrange
        $world = supplyWorld();
        TestRecords::gasSupplyReceipt($world['assignment']);
        workOnSupplyAs('organization.admin', $world['owner'], $world['building']);

        // Act & Assert
        expect(fn () => DB::table('building_vendor_assignments')->where('id', $world['assignment'])->update(['status' => 'cancelled']))
            ->toThrow(QueryException::class, 'its gas_supply_receipts are draft (must be cancelled)');
    });

    it('is cancelled once they are', function () {
        // Arrange
        $world = supplyWorld();
        $id = TestRecords::gasSupplyReceipt($world['assignment']);
        DB::table('gas_supply_receipts')->where('id', $id)->update(['status' => 'cancelled']);

        // Act
        DB::table('building_vendor_assignments')->where('id', $world['assignment'])->update(['status' => 'cancelled']);

        // Assert
        expect(DB::table('building_vendor_assignments')->where('id', $world['assignment'])->value('status'))->toBe('cancelled');
    });
});
