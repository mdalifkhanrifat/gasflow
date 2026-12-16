<?php

/**
 * The generic rule that keeps rows the system relies on (design V7.53):
 * LifecycleSchema::retainRows(), as the meter type main uses it.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function retainedMeterTypeStays(Closure $write): void
{
    expect($write)->toThrow(QueryException::class, 'meter_type_catalog main is kept: the system relies on it');
}

describe('a retained row', function () {
    it('is not switched off by its status', function (string $status) {
        // Act & Assert
        retainedMeterTypeStays(fn () => DB::table('meter_type_catalog')->where('code', 'main')->update(['status' => $status]));
    })->with(['inactive', 'archived']);

    it('is not switched off by its flag', function () {
        // Act & Assert
        retainedMeterTypeStays(fn () => DB::table('meter_type_catalog')->where('code', 'main')->update(['is_active' => false]));
    });

    it('is not deleted', function () {
        // Act & Assert
        retainedMeterTypeStays(fn () => DB::table('meter_type_catalog')->where('code', 'main')->delete());
    });

    it('is still renamed', function () {
        // Act
        DB::table('meter_type_catalog')->where('code', 'main')->update(['name' => 'Main gas meter', 'translations' => '{"bn":{"name":"প্রধান মিটার"}}']);

        // Assert
        expect(DB::table('meter_type_catalog')->where('code', 'main')->value('name'))->toBe('Main gas meter');
    });
});

describe('a row that is not retained', function () {
    it('is switched off', function () {
        // Act
        DB::table('meter_type_catalog')->where('code', 'sub_meter')->update(['status' => 'inactive']);

        // Assert
        expect((bool) DB::table('meter_type_catalog')->where('code', 'sub_meter')->value('is_active'))->toBeFalse();
    });
});

describe('the maintenance override on a retained row', function () {
    beforeEach(function () {
        $this->operator = DB::connection('pgsql_maintenance');
        $this->operator->beginTransaction();
    });

    afterEach(function () {
        $this->operator->rollBack();
    });

    it('may still switch it off', function () {
        // Arrange
        $this->operator->select(
            "select set_config('app.maintenance_override', 'on', true), set_config('app.lifecycle_reason', ?, true)",
            ['Ticket #12: main meters move to a new type'],
        );

        // Act
        $this->operator->table('meter_type_catalog')->where('code', 'main')->update(['status' => 'inactive']);

        // Assert
        expect((bool) $this->operator->table('meter_type_catalog')->where('code', 'main')->value('is_active'))->toBeFalse();
    });
});

describe('declaring the retained rows', function () {
    it('is not for the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'code', keys: ['main'], name: 'main'))
            ->toThrow(QueryException::class, 'permission denied');
    });

    it('refuses a key no row has', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'code', keys: ['ghost'], name: 'ghost', connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'No row of meter_type_catalog has code: ghost');
    });

    it('refuses an unknown key column', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'slug', keys: ['main'], name: 'main', connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'Column meter_type_catalog.slug does not exist');
    });

    it('refuses an empty list', function () {
        // Act & Assert
        expect(fn () => LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'code', keys: [], name: 'none', connection: 'pgsql_migrations'))
            ->toThrow(QueryException::class, 'Name at least one row of meter_type_catalog to retain');
    });
});
