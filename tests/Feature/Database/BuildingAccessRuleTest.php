<?php

/**
 * The generic building access rule (owner decision D81-3, design V7.44):
 * LifecycleSchema::requireBuildingAccess() refuses a write by another
 * organization than the building's owner unless its grant has one of the
 * named access roles. Who writes which table is tested in
 * Buildings/MasterDataPermissionsTest.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function holdsBuildingAccess(int $organizationId, int $buildingId, string $accessRoles): bool
{
    return (bool) DB::scalar('select organization_holds_building_access(?, ?, ?::text[])', [$organizationId, $buildingId, $accessRoles]);
}

describe('building access', function () {
    it('is the owner\'s without any grant', function () {
        // Arrange
        $ownerId = TestRecords::organization();
        $buildingId = TestRecords::building($ownerId);

        // Act
        $holds = [holdsBuildingAccess($ownerId, $buildingId, '{}'), holdsBuildingAccess(TestRecords::organization(), $buildingId, '{building_manager}')];

        // Assert
        expect($holds)->toBe([true, false]);
    });

    it('follows the role, status and dates of a grant', function (array $grant, bool $expected) {
        // Arrange
        $buildingId = TestRecords::building();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $granteeId, $grant);

        // Act
        $holds = holdsBuildingAccess($granteeId, $buildingId, '{building_manager,meter_reader}');

        // Assert
        expect($holds)->toBe($expected);
    })->with([
        'a named role' => [['access_role' => 'meter_reader'], true],
        'another role' => [['access_role' => 'auditor'], false],
        'revoked' => [['access_role' => 'meter_reader', 'status' => 'revoked'], false],
        'not started' => [fn () => ['access_role' => 'meter_reader', 'valid_from' => today()->addWeek()->toDateString()], false],
        'over' => [fn () => ['access_role' => 'meter_reader', 'valid_from' => today()->subMonth()->toDateString(), 'valid_to' => today()->subWeek()->toDateString()], false],
    ]);
});

describe('the rule', function () {
    it('tells whose building it is', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $granteeId, ['access_role' => 'read_only']);
        $userId = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($granteeId, $userId), 'organization.admin');
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $granteeId]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('flats')->insert(['building_id' => $buildingId, 'code' => 'NEW-1']))
            ->toThrow(QueryException::class, "flats new row: building {$buildingId} is written by its owner or under a grant as building_manager, not by organization {$granteeId}");
    });

    it('passes with the maintenance override', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $buildingId = operatorBuilding($operator, operatorOrganization($operator));
        setDatabaseContext(['maintenance_override' => 'on', 'lifecycle_reason' => 'Flat list on paper'], $operator);

        // Act
        $id = $operator->table('flats')->insertGetId(['building_id' => $buildingId, 'code' => 'OPS-1']);

        // Assert
        try {
            expect($operator->table('flats')->where('id', $id)->exists())->toBeTrue();
        } finally {
            $operator->rollBack();
        }
    });

    it('refuses wrong arguments', function (array $arguments, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::requireBuildingAccess(...$arguments, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'a table outside the standard' => [['table' => 'migrations', 'operations' => ['INSERT']], 'Table migrations is not registered in lifecycle_entities'],
        'no operation' => [['table' => 'flats', 'operations' => []], 'Operations must be INSERT, UPDATE or DELETE'],
        'another operation' => [['table' => 'flats', 'operations' => ['TRUNCATE']], 'Operations must be INSERT, UPDATE or DELETE'],
        'an unknown access role' => [['table' => 'flats', 'operations' => ['INSERT'], 'accessRoles' => ['building_manager', 'plumber']], 'Unknown access role of a building grant: plumber'],
        'a missing column' => [['table' => 'customers', 'operations' => ['INSERT']], 'Table customers has no BIGINT column building_id'],
        'a parent without a building' => [['table' => 'flat_occupancies', 'operations' => ['INSERT'], 'buildingColumn' => 'customer_id', 'parentTable' => 'customers'], 'Parent table customers needs a building_id column'],
    ]);

    it('is declared by migrations only', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::requireBuildingAccess('flats', ['INSERT']))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_require_building_access');
    });
});

describe('a permission in any building', function () {
    it('has no parent row', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::requirePermission('flats', 'flat.manage', ['INSERT'], LifecycleSchema::ANY_BUILDING, 'buildings', 'pgsql_migrations'))
                ->toThrow(QueryException::class, 'Parent table buildings needs a building_id column');
        } finally {
            $owner->rollBack();
        }
    });
});
