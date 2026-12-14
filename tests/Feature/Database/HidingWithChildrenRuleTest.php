<?php

/**
 * The generic rule against hiding a parent with live children (design
 * V7.46): LifecycleSchema::refuseHidingWithChildren(), as buildings use it
 * for their flats and the grants still pending or active.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function hideBuilding(int $buildingId): void
{
    DB::table('buildings')->where('id', $buildingId)->delete();
}

function isHiddenBuilding(int $buildingId): bool
{
    return (bool) DB::table('buildings')->where('id', $buildingId)->value('is_deleted');
}

describe('a parent with live children', function () {
    it('is not hidden', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::flat($buildingId);

        // Act & Assert
        expect(fn () => hideBuilding($buildingId))
            ->toThrow(QueryException::class, "buildings {$buildingId} cannot be deleted: it still has 1 flats");
    });

    it('is not hidden by its deletion date either', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::flat($buildingId);

        // Act & Assert
        expect(fn () => DB::table('buildings')->where('id', $buildingId)->update(['deleted_at' => now()]))
            ->toThrow(QueryException::class, 'cannot be deleted');
    });

    it('is not hidden while a child has a named status', function (string $status) {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::accessGrant($buildingId, TestRecords::organization(), ['status' => $status]);

        // Act & Assert
        expect(fn () => hideBuilding($buildingId))
            ->toThrow(QueryException::class, 'it still has 1 building_access_grants (pending or active)');
    })->with(['pending', 'active']);

    it('may still change otherwise', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::flat($buildingId);

        // Act
        DB::table('buildings')->where('id', $buildingId)->update(['name' => 'Renamed']);

        // Assert
        expect(DB::table('buildings')->where('id', $buildingId)->value('name'))->toBe('Renamed');
    });
});

describe('a parent without live children', function () {
    it('is hidden once its children are hidden', function () {
        // Arrange
        $buildingId = TestRecords::building();
        DB::table('flats')->where('id', TestRecords::flat($buildingId))->delete();

        // Act
        hideBuilding($buildingId);

        // Assert
        expect(isHiddenBuilding($buildingId))->toBeTrue();
    });

    it('is hidden once no child has a named status', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::accessGrant($buildingId, TestRecords::organization(), ['status' => 'revoked']);

        // Act
        hideBuilding($buildingId);

        // Assert
        expect(isHiddenBuilding($buildingId))->toBeTrue();
    });
});

describe('declaring the rule', function () {
    it('is not for the runtime role', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::refuseHidingWithChildren('buildings', child: 'flats', foreignKey: 'building_id'))
            ->toThrow(QueryException::class, 'permission denied');
    });

    it('refuses an unknown child status', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::refuseHidingWithChildren('buildings', child: 'flats', foreignKey: 'building_id', childStatuses: ['haunted'], connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'Unknown status of flats: haunted');
    });
});
