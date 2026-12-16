<?php

/**
 * The generic rules between a hidden parent and its children (design V7.47):
 * LifecycleSchema::refuseHidingWithCurrentChildren(), as flats and customers
 * use it for their occupancies (a cancelled one does not count, V7.51), and refuseChildrenOfHiddenParent(), as flats
 * use it for their building.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * A flat and its customer, living there until the given day (null: open-ended).
 *
 * @return array{flats: int, customers: int}
 */
function occupiedFlat(?string $until): array
{
    $flatId = TestRecords::flat();
    $occupancyId = TestRecords::occupancy($flatId, '2026-01-01', ['valid_to' => $until]);

    return ['flats' => $flatId, 'customers' => (int) DB::table('flat_occupancies')->where('id', $occupancyId)->value('customer_id')];
}

describe('a parent with a current dated child', function () {
    it('is not hidden', function (string $table, ?int $days) {
        // Arrange
        $id = occupiedFlat($days === null ? null : DB::scalar('select (current_date + ?::int)::text', [$days]))[$table];

        // Act & Assert
        expect(fn () => DB::table($table)->where('id', $id)->delete())
            ->toThrow(QueryException::class, "{$table} {$id} cannot be deleted: it still has 1 flat_occupancies");
    })->with(['flats', 'customers'])->with(['open-ended' => [null], 'ending today' => [0]]);

    it('is hidden once the child has ended', function (string $table) {
        // Arrange
        $id = occupiedFlat(DB::scalar('select (current_date - 1)::text'))[$table];

        // Act
        DB::table($table)->where('id', $id)->delete();

        // Assert
        expect(DB::table($table)->where('id', $id)->value('is_deleted'))->toBeTrue();
    })->with(['flats', 'customers']);

    it('is hidden once the child was cancelled', function (string $table) {
        // Arrange
        $ids = occupiedFlat(null);
        DB::table('flat_occupancies')->where('flat_id', $ids['flats'])->update(['status' => 'cancelled']);

        // Act
        DB::table($table)->where('id', $ids[$table])->delete();

        // Assert
        expect(DB::table($table)->where('id', $ids[$table])->value('is_deleted'))->toBeTrue();
    })->with(['flats', 'customers']);
});

describe('a hidden parent', function () {
    it('gets no new child', function () {
        // Arrange
        $buildingId = TestRecords::building();
        DB::table('buildings')->where('id', $buildingId)->delete();

        // Act & Assert
        expect(fn () => TestRecords::flat($buildingId))
            ->toThrow(QueryException::class, "buildings {$buildingId} is deleted");
    });

    it('does not get a hidden child back', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $flatId = TestRecords::flat($buildingId);
        DB::table('flats')->where('id', $flatId)->delete();
        DB::table('buildings')->where('id', $buildingId)->delete();

        // Act & Assert
        expect(fn () => DB::table('flats')->where('id', $flatId)->update(['deleted_at' => null]))
            ->toThrow(QueryException::class, "buildings {$buildingId} is deleted");
    });
});

describe('declaring the rules', function () {
    it('is not for the runtime role', function (Closure $declare) {
        // Act & Assert
        expect(fn () => $declare(null))->toThrow(QueryException::class, 'permission denied');
    })->with('hidden parent rules');

    it('refuses an unknown column', function (Closure $declare) {
        // Act & Assert
        expect(fn () => $declare('pgsql_migrations'))->toThrow(QueryException::class, 'does not exist');
    })->with('hidden parent rules');
});

dataset('hidden parent rules', [
    'current children' => [fn (?string $connection) => LifecycleSchema::refuseHidingWithCurrentChildren('flats', child: 'flat_occupancies', foreignKey: 'flat_id', untilColumn: 'left_on', connection: $connection)],
    'current children in a status' => [fn (?string $connection) => LifecycleSchema::refuseHidingWithCurrentChildren('flats', child: 'flat_occupancies', foreignKey: 'flat_id', untilColumn: 'left_on', connection: $connection, childStatuses: ['active'])],
    'children of a hidden parent' => [fn (?string $connection) => LifecycleSchema::refuseChildrenOfHiddenParent('flats', parent: 'buildings', foreignKey: 'house_id', connection: $connection)],
]);
