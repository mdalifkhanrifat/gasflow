<?php

/**
 * The rule against hiding a parent with live children, for children that
 * name the parent by another key than id (design V7.53):
 * LifecycleSchema::refuseHidingWithChildren(..., parentKey:), as meter
 * types use it for their meters.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function hideMeterTypeByCode(string $code): void
{
    DB::table('meter_type_catalog')->where('code', $code)->delete();
}

describe('a meter type its meters use', function () {
    it('is not hidden', function () {
        // Arrange
        TestRecords::meter(overrides: ['meter_type' => 'common_area']);

        // Act & Assert
        expect(fn () => hideMeterTypeByCode('common_area'))
            ->toThrow(QueryException::class, 'meter_type_catalog common_area cannot be deleted: it still has 1 meters');
    });

    it('is still switched off', function () {
        // Arrange
        TestRecords::meter(overrides: ['meter_type' => 'common_area']);

        // Act
        DB::table('meter_type_catalog')->where('code', 'common_area')->update(['status' => 'inactive']);

        // Assert
        expect(DB::table('meter_type_catalog')->where('code', 'common_area')->value('status'))->toBe('inactive');
    });
});

describe('a meter type without live meters', function () {
    it('is hidden once its meters are deleted', function () {
        // Arrange
        $meterId = TestRecords::meter(overrides: ['meter_type' => 'common_area']);
        DB::table('meters')->where('id', $meterId)->delete();

        // Act
        hideMeterTypeByCode('common_area');

        // Assert
        expect((bool) DB::table('meter_type_catalog')->where('code', 'common_area')->value('is_deleted'))->toBeTrue();
    });
});

describe('declaring the rule by key', function () {
    it('is not for the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::refuseHidingWithChildren('meter_type_catalog', child: 'meters', foreignKey: 'meter_type', parentKey: 'code'))
            ->toThrow(QueryException::class, 'permission denied');
    });

    it('refuses an unknown parent key', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::refuseHidingWithChildren('meter_type_catalog', child: 'meters', foreignKey: 'meter_type', parentKey: 'slug', connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'Column meter_type_catalog.slug does not exist');
    });
});
