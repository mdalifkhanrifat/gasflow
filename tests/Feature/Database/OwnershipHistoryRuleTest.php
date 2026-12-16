<?php

/**
 * Building ownership and gas vendor history (design V7.48): the generic
 * rules LifecycleSchema::requireParentKind() and limitTotalOverTime(), and
 * how a vendor assignment moves on and stays fixed once it has ended.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * An owner of the building with the given share, from the day given.
 */
function ownerShare(int $buildingId, ?string $share, string $from, ?string $until = null): int
{
    return (int) DB::table('building_ownerships')->insertGetId([
        'building_id' => $buildingId, 'owner_name' => 'Owner', 'ownership_share' => $share,
        'valid_from' => $from, 'valid_to' => $until,
    ]);
}

describe('a gas vendor assignment', function () {
    it('needs a gas vendor organization', function () {
        // Arrange
        $ownerId = TestRecords::organization(['organization_type' => 'building_owner']);

        // Act & Assert
        expect(fn () => TestRecords::vendorAssignment(TestRecords::building(), '2026-01-01', ['vendor_organization_id' => $ownerId]))
            ->toThrow(QueryException::class, "organizations {$ownerId} is building_owner");
    });

    it('is not reopened once ended or cancelled', function (string $status) {
        // Arrange
        $id = TestRecords::vendorAssignment(TestRecords::building(), '2025-01-01', ['valid_to' => '2025-12-31', 'status' => $status]);

        // Act & Assert
        expect(fn () => DB::table('building_vendor_assignments')->where('id', $id)->update(['status' => 'active']))
            ->toThrow(QueryException::class, "Status transition {$status} -> active is not allowed");
    })->with(['ended', 'cancelled']);

    it('keeps its dates once ended', function () {
        // Arrange
        $id = TestRecords::vendorAssignment(TestRecords::building(), '2025-01-01', ['valid_to' => '2025-12-31', 'status' => 'ended']);

        // Act & Assert
        expect(fn () => DB::table('building_vendor_assignments')->where('id', $id)->update(['valid_to' => '2026-03-31']))
            ->toThrow(QueryException::class, 'valid_to can no longer change');
    });

    it('never changes its vendor', function () {
        // Arrange
        $id = TestRecords::vendorAssignment(TestRecords::building(), '2026-01-01');

        // Act & Assert
        expect(fn () => DB::table('building_vendor_assignments')->where('id', $id)->update(['vendor_organization_id' => TestRecords::organization()]))
            ->toThrow(QueryException::class, 'vendor_organization_id can no longer change');
    });

    it('is ended while active', function () {
        // Arrange
        $id = TestRecords::vendorAssignment(TestRecords::building(), '2026-01-01');

        // Act
        DB::table('building_vendor_assignments')->where('id', $id)->update(['valid_to' => '2026-06-30', 'status' => 'ended']);

        // Assert
        expect(DB::table('building_vendor_assignments')->where('id', $id)->value('status'))->toBe('ended');
    });
});

describe('the owners of a building', function () {
    it('hold at most 100% on any day', function () {
        // Arrange
        $buildingId = TestRecords::building();
        ownerShare($buildingId, '60', '2026-01-01');

        // Act & Assert
        expect(fn () => ownerShare($buildingId, '50', '2025-01-01', '2026-02-28'))
            ->toThrow(QueryException::class, 'ownership_share adds up to 110.0000 on 2026-01-01');
    });

    it('hand over their share from one day to the next', function () {
        // Arrange
        $buildingId = TestRecords::building();
        ownerShare($buildingId, '100', '2025-01-01', '2025-12-31');

        // Act
        ownerShare($buildingId, '100', '2026-01-01');

        // Assert
        expect(DB::table('building_ownerships')->where('building_id', $buildingId)->sum('ownership_share'))->toEqual(200);
    });

    it('count only shares they have', function () {
        // Arrange
        $buildingId = TestRecords::building();
        ownerShare($buildingId, '100', '2026-01-01');

        // Act
        ownerShare($buildingId, null, '2026-01-01');

        // Assert
        expect(DB::table('building_ownerships')->where('building_id', $buildingId)->count())->toBe(2);
    });

    it('cannot raise a share past the rest', function () {
        // Arrange
        $buildingId = TestRecords::building();
        ownerShare($buildingId, '70', '2026-01-01');
        $id = ownerShare($buildingId, '30', '2026-01-01');

        // Act & Assert
        expect(fn () => DB::table('building_ownerships')->where('id', $id)->update(['ownership_share' => 31]))
            ->toThrow(QueryException::class, 'adds up to 101.0000');
    });
});

describe('a deleted building', function () {
    it('gets no new owner or vendor', function (Closure $add) {
        // Arrange
        $buildingId = TestRecords::building();
        DB::table('buildings')->where('id', $buildingId)->delete();

        // Act & Assert
        expect(fn () => $add($buildingId))->toThrow(QueryException::class, "buildings {$buildingId} is deleted");
    })->with([
        'owner' => [fn (int $buildingId) => ownerShare($buildingId, '100', '2026-01-01')],
        'vendor' => [fn (int $buildingId) => TestRecords::vendorAssignment($buildingId, '2026-01-01')],
    ]);
});

describe('declaring the history rules', function () {
    it('is not for the runtime role', function (Closure $declare) {
        // Act & Assert
        expect(fn () => $declare(null, 'organization_type'))->toThrow(QueryException::class, 'permission denied');
    })->with('history rules');

    it('refuses an unknown column', function (Closure $declare) {
        // Act & Assert
        expect(fn () => $declare('pgsql_migrations', 'kind'))->toThrow(QueryException::class, 'does not exist');
    })->with('history rules');
});

dataset('history rules', [
    'parent kind' => [fn (?string $connection, string $column) => LifecycleSchema::requireParentKind('building_vendor_assignments', parent: 'organizations',
        foreignKey: 'vendor_organization_id', column: $column, kinds: ['gas_vendor'], name: 'vendor', connection: $connection)],
    'total over time' => [fn (?string $connection, string $column) => LifecycleSchema::limitTotalOverTime('building_ownerships',
        group: 'building_id', amount: $column === 'kind' ? 'share' : 'ownership_share', from: 'valid_from', until: 'valid_to', ceiling: 100, name: 'share', connection: $connection)],
]);
