<?php

/**
 * The generic required-children rule (design 08 §2.3c, V7.36, D73-2) on the
 * fixture tables lifecycle_test_bundles and lifecycle_test_bundle_parts: a
 * bundle becomes ready only with at least one included part.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function fixtureBundle(): int
{
    return (int) DB::table('lifecycle_test_bundles')->insertGetId(['name' => 'Bundle']);
}

function fixtureBundlePart(int $bundleId, bool $included = true): int
{
    return (int) DB::table('lifecycle_test_bundle_parts')->insertGetId(['bundle_id' => $bundleId, 'included' => $included]);
}

function makeBundleReady(int $bundleId): void
{
    DB::table('lifecycle_test_bundles')->where('id', $bundleId)->update(['status' => 'ready']);
}

describe('a parent that needs children', function () {
    it('is refused without any child', function () {
        // Arrange
        $bundleId = fixtureBundle();

        // Act & Assert
        expect(fn () => makeBundleReady($bundleId))
            ->toThrow(QueryException::class, "lifecycle_test_bundles {$bundleId} cannot become ready: it has no lifecycle_test_bundle_parts with included");
    });

    it('is refused when created in the status', function () {
        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_bundles')->insert(['name' => 'Bundle', 'status' => 'ready']))
            ->toThrow(QueryException::class, 'cannot become ready');
    });

    it('is allowed with a child that has the flag', function () {
        // Arrange
        $bundleId = fixtureBundle();
        fixtureBundlePart($bundleId);

        // Act
        makeBundleReady($bundleId);

        // Assert
        expect(DB::table('lifecycle_test_bundles')->where('id', $bundleId)->value('status'))->toBe('ready');
    });

    it('does not count a child without the flag', function () {
        // Arrange
        $bundleId = fixtureBundle();
        fixtureBundlePart($bundleId, included: false);

        // Act & Assert
        expect(fn () => makeBundleReady($bundleId))->toThrow(QueryException::class, 'cannot become ready');
    });

    it('does not count a hidden child', function () {
        // Arrange
        $bundleId = fixtureBundle();
        $partId = fixtureBundlePart($bundleId);
        DB::table('lifecycle_test_bundle_parts')->where('id', $partId)->delete();

        // Act & Assert
        expect(fn () => makeBundleReady($bundleId))->toThrow(QueryException::class, 'cannot become ready');
    });

    it('does not count a child of another parent', function () {
        // Arrange
        $bundleId = fixtureBundle();
        fixtureBundlePart(fixtureBundle());

        // Act & Assert
        expect(fn () => makeBundleReady($bundleId))->toThrow(QueryException::class, 'cannot become ready');
    });

    it('leaves the other statuses free', function () {
        // Arrange
        $bundleId = fixtureBundle();

        // Act
        DB::table('lifecycle_test_bundles')->where('id', $bundleId)->update(['status' => 'archived']);

        // Assert
        expect(DB::table('lifecycle_test_bundles')->where('id', $bundleId)->value('status'))->toBe('archived');
    });

    it('is checked on entering only', function () {
        // Arrange
        $bundleId = fixtureBundle();
        $partId = fixtureBundlePart($bundleId);
        makeBundleReady($bundleId);
        DB::table('lifecycle_test_bundle_parts')->where('id', $partId)->update(['included' => false]);

        // Act
        DB::table('lifecycle_test_bundles')->where('id', $bundleId)->update(['name' => 'Renamed', 'status' => 'ready']);

        // Assert
        expect(DB::table('lifecycle_test_bundles')->where('id', $bundleId)->value('name'))->toBe('Renamed');
    });
});

describe('maintenance override', function () {
    it('may break the rule', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $bundleId = (int) $operator->table('lifecycle_test_bundles')->insertGetId(['name' => 'Bundle']);
        $operator->select(
            "select set_config('app.maintenance_override', 'on', true), set_config('app.lifecycle_reason', ?, true)",
            ['Audit request #32: bundle fixed by hand'],
        );

        // Act
        try {
            $operator->table('lifecycle_test_bundles')->where('id', $bundleId)->update(['status' => 'ready']);
            $status = $operator->table('lifecycle_test_bundles')->where('id', $bundleId)->value('status');
        } finally {
            $operator->rollBack();
        }

        // Assert
        expect($status)->toBe('ready');
    });
});

describe('declaring the rule', function () {
    // The helper needs the owner role; its changes are rolled back after each test.
    beforeEach(function () {
        $this->owner = DB::connection('pgsql_migrations');
        $this->owner->beginTransaction();
    });

    afterEach(function () {
        $this->owner->rollBack();
    });

    it('creates one named trigger', function () {
        // Act
        $count = $this->owner->table('pg_trigger')->where('tgname', 'trg_lifecycle_test_bundles_needs_parts')->count();

        // Assert
        expect($count)->toBe(1);
    });

    it('lets the integrity role lock the children', function () {
        // Act
        $lockable = $this->owner->scalar("select has_column_privilege('gasflow_integrity', 'lifecycle_test_bundle_parts', 'id', 'UPDATE')");

        // Assert
        expect($lockable)->toBeTrue();
    });

    it('replaces the rule when it is declared again', function () {
        // Arrange
        LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_bundle_parts', 'bundle_id',
            whenStatuses: ['ready'], name: 'parts', connection: 'pgsql_migrations');
        $bundleId = (int) $this->owner->table('lifecycle_test_bundles')->insertGetId(['name' => 'Bundle']);
        $this->owner->table('lifecycle_test_bundle_parts')->insert(['bundle_id' => $bundleId, 'included' => false]);

        // Act
        $this->owner->table('lifecycle_test_bundles')->where('id', $bundleId)->update(['status' => 'ready']);

        // Assert
        expect($this->owner->table('lifecycle_test_bundles')->where('id', $bundleId)->value('status'))->toBe('ready');
    });

    it('refuses what it cannot check', function (Closure $declare, string $message) {
        // Act & Assert
        expect($declare)->toThrow(QueryException::class, $message);
    })->with([
        'unknown status' => [fn () => LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_bundle_parts', 'bundle_id', ['sealed'], connection: 'pgsql_migrations'), 'Unknown status of lifecycle_test_bundles: sealed'],
        'no status' => [fn () => LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_bundle_parts', 'bundle_id', [], connection: 'pgsql_migrations'), 'Name at least one status'],
        'missing column' => [fn () => LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_bundle_parts', 'group_id', ['ready'], connection: 'pgsql_migrations'), 'Column lifecycle_test_bundle_parts.group_id does not exist'],
        'flag that is not boolean' => [fn () => LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_bundle_parts', 'bundle_id', ['ready'], childFlag: 'note', connection: 'pgsql_migrations'), 'has no BOOLEAN column note'],
        'unregistered child' => [fn () => LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_pieces', 'bundle_id', ['ready'], connection: 'pgsql_migrations'), 'Table lifecycle_test_pieces is not registered'],
        'long trigger name' => [fn () => LifecycleSchema::requireChildren('lifecycle_test_bundles', 'lifecycle_test_bundle_parts', 'bundle_id', ['ready'], name: str_repeat('x', 40), connection: 'pgsql_migrations'), 'longer than 63 characters'],
    ]);

    it('cannot be called by the runtime role', function () {
        // Act & Assert
        expect(fn () => DB::select("select lifecycle_require_children('lifecycle_test_bundles', 'x', 'lifecycle_test_bundle_parts', 'bundle_id', array['ready'])"))
            ->toThrow(QueryException::class, 'permission denied for function');
    });
});
