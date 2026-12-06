<?php

/**
 * The generic feature rule (owner decision D73-3, design V7.37):
 * LifecycleSchema::requireFeature() refuses a write unless the row's
 * building has the feature in its running subscription. Fixture tables
 * lifecycle_test_supply_rows (its own building) and
 * lifecycle_test_supply_notes (the building of its parent row) need
 * module.gas_supply.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * A building of a new organization, subscribed to a plan with the given
 * features (none: no subscription).
 *
 * @param  list<string>|null  $features
 * @return array{organization: int, building: int}
 */
function featureRuleBuilding(?array $features): array
{
    $organizationId = TestRecords::organization();
    $buildingId = TestRecords::building($organizationId);
    if ($features !== null) {
        TestRecords::buildingSubscription([
            'building_id' => $buildingId, 'plan_version_id' => TestRecords::activePlanVersion(null, '2026-01-01', $features),
        ]);
    }

    return ['organization' => $organizationId, 'building' => $buildingId];
}

/**
 * The runtime role acting as a new member (no role) of the organization.
 */
function writeSupplyAs(int $organizationId): void
{
    $userId = TestRecords::user();
    TestRecords::membership($organizationId, $userId);
    useAppRole();
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
}

function newSupplyRow(int $buildingId): int
{
    return (int) DB::table('lifecycle_test_supply_rows')->insertGetId(['building_id' => $buildingId, 'note' => 'Cylinder delivered']);
}

describe('a write under the feature rule', function () {
    it('is allowed when the building\'s plan has the feature', function () {
        // Arrange
        $world = featureRuleBuilding(['module.billing', 'module.gas_supply']);
        writeSupplyAs($world['organization']);

        // Act
        $id = newSupplyRow($world['building']);

        // Assert
        expect(DB::table('lifecycle_test_supply_rows')->where('id', $id)->value('building_id'))->toBe($world['building']);
    });

    it('is refused when the building\'s plan lacks the feature', function (?array $features) {
        // Arrange
        $world = featureRuleBuilding($features);
        writeSupplyAs($world['organization']);

        // Act & Assert
        expect(fn () => newSupplyRow($world['building']))
            ->toThrow(QueryException::class, "lifecycle_test_supply_rows new row: building {$world['building']} has no module.gas_supply in its subscription");
    })->with([
        'other features only' => [['module.billing']],
        'no subscription' => [null],
    ]);

    it('is refused on a change once the feature is gone', function () {
        // Arrange
        $world = featureRuleBuilding(['module.gas_supply']);
        $id = newSupplyRow($world['building']);
        DB::table('building_subscriptions')->where('building_id', $world['building'])->update(['status' => 'cancelled']);
        writeSupplyAs($world['organization']);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_supply_rows')->where('id', $id)->update(['note' => 'Late note']))
            ->toThrow(QueryException::class, "lifecycle_test_supply_rows {$id}: building {$world['building']} has no module.gas_supply");
    });

    it('leaves a write made by another rule to that rule', function () {
        // Arrange: changing a note copies it to its supply row (fixture trigger)
        $world = featureRuleBuilding(['module.gas_supply']);
        $rowId = newSupplyRow($world['building']);
        $noteId = (int) DB::table('lifecycle_test_supply_notes')->insertGetId(['supply_row_id' => $rowId, 'note' => 'First']);
        DB::table('building_subscriptions')->where('building_id', $world['building'])->update(['status' => 'cancelled']);
        writeSupplyAs($world['organization']);

        // Act
        DB::table('lifecycle_test_supply_notes')->where('id', $noteId)->update(['note' => 'Copied']);

        // Assert
        expect(DB::table('lifecycle_test_supply_rows')->where('id', $rowId)->value('note'))->toBe('Copied');
    });

    it('leaves the operations it does not name', function () {
        // Arrange: the note rule names INSERT only
        $world = featureRuleBuilding(['module.gas_supply']);
        $rowId = newSupplyRow($world['building']);
        $noteId = (int) DB::table('lifecycle_test_supply_notes')->insertGetId(['supply_row_id' => $rowId, 'note' => 'First']);
        DB::table('building_subscriptions')->where('building_id', $world['building'])->update(['status' => 'cancelled']);
        writeSupplyAs($world['organization']);

        // Act
        DB::table('lifecycle_test_supply_notes')->where('id', $noteId)->update(['note' => 'Second']);

        // Assert
        expect(DB::table('lifecycle_test_supply_notes')->where('id', $noteId)->value('note'))->toBe('Second');
    });

    it('reads the building of the parent row', function (?array $features, bool $allowed) {
        // Arrange
        $world = featureRuleBuilding($features);
        $rowId = newSupplyRow($world['building']);
        writeSupplyAs($world['organization']);
        $write = fn () => DB::table('lifecycle_test_supply_notes')->insert(['supply_row_id' => $rowId, 'note' => 'Meter sealed']);

        // Act & Assert
        if ($allowed) {
            $write();
            expect(DB::table('lifecycle_test_supply_notes')->where('supply_row_id', $rowId)->count())->toBe(1);
        } else {
            expect($write)->toThrow(QueryException::class, "lifecycle_test_supply_notes new row: building {$world['building']} has no module.gas_supply");
        }
    })->with([
        'with the feature' => [['module.gas_supply'], true],
        'without it' => [['module.billing'], false],
    ]);

    it('does not bind the test login, which bypasses row-level security', function () {
        // Arrange
        $world = featureRuleBuilding(null);

        // Act
        $id = newSupplyRow($world['building']);

        // Assert
        expect(DB::table('lifecycle_test_supply_rows')->where('id', $id)->exists())->toBeTrue();
    });
});

describe('declaring the feature rule', function () {
    it('is declared by migrations only', function (string $role) {
        // Act
        $allowed = DB::selectOne(
            "select has_function_privilege(?, 'lifecycle_require_feature(text, text, text[], text, text)', 'EXECUTE') as allowed", [$role],
        )->allowed;

        // Assert
        expect($allowed)->toBeFalse();
    })->with(['gasflow_app', 'gasflow_maintenance']);

    it('names one trigger per table and feature', function () {
        // Act
        $triggers = DB::table('pg_trigger')->whereRaw("tgrelid in ('lifecycle_test_supply_rows'::regclass, 'lifecycle_test_supply_notes'::regclass)")
            ->where('tgname', 'like', '%\_feature\_%')->orderBy('tgname')->pluck('tgname')->all();

        // Assert
        expect($triggers)->toBe(['trg_lifecycle_test_supply_notes_feature_module_gas_supply', 'trg_lifecycle_test_supply_rows_feature_module_gas_supply']);
    });

    it('refuses wrong arguments', function (array $arguments, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::requireFeature(...$arguments, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unregistered table' => [['public_id_test_records', 'module.billing', ['INSERT']], 'Table public_id_test_records is not registered in lifecycle_entities'],
        'unknown feature' => [['lifecycle_test_supply_rows', 'module.teleport', ['INSERT']], 'Feature module.teleport is not in the catalogue'],
        'no operation' => [['lifecycle_test_supply_rows', 'module.billing', []], 'Operations must be INSERT, UPDATE or DELETE'],
        'unknown operation' => [['lifecycle_test_supply_rows', 'module.billing', ['TRUNCATE']], 'Operations must be INSERT, UPDATE or DELETE'],
        'missing building column' => [['lifecycle_test_supply_notes', 'module.billing', ['INSERT']], 'Table lifecycle_test_supply_notes has no BIGINT column building_id'],
        'parent without a building' => [['lifecycle_test_supply_notes', 'module.billing', ['INSERT'], 'supply_row_id', 'lifecycle_test_supply_notes'], 'Parent table lifecycle_test_supply_notes needs a building_id column'],
    ]);

    it('refuses a trigger name longer than PostgreSQL keeps', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();
        $owner->table('feature_catalog')->insert(['feature_code' => 'reporting.seasonal_flat_usage', 'module_code' => 'reporting', 'description' => 'Seasonal usage']);

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::requireFeature('lifecycle_test_supply_rows', 'reporting.seasonal_flat_usage', ['INSERT'], connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, 'Trigger name trg_lifecycle_test_supply_rows_feature_reporting_seasonal_flat_usage is longer than 63 characters');
        } finally {
            $owner->rollBack();
        }
    });
});
