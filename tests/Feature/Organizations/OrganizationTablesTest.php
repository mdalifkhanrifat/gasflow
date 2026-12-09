<?php

/**
 * Migration group 3, part 2: organizations, memberships and scope-aware roles
 * (design 02 §1 and §16, V7.7; design SQL tests 25 and 26).
 */

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

describe('lifecycle registration', function () {
    it('registers each table with the policies of the design', function (string $table, string $module, string $class, string $softDelete, string $hardDelete) {
        // Arrange: migration group 3 has run

        // Act
        $entity = DB::table('lifecycle_entities')->where('entity_name', $table)->first();

        // Assert
        expect([$entity->module, $entity->record_class, $entity->soft_delete_policy, $entity->hard_delete_policy])
            ->toBe([$module, $class, $softDelete, $hardDelete]);
    })->with([
        ['roles', 'identity', 'configuration', 'allowed', 'forbidden'],
        ['permissions', 'identity', 'configuration', 'allowed', 'forbidden'],
        ['role_permissions', 'identity', 'pivot', 'allowed', 'allowed'],
        ['platform_user_roles', 'identity', 'pivot', 'allowed', 'allowed'],
        ['organizations', 'organizations', 'master', 'allowed', 'forbidden'],
        ['organization_memberships', 'tenancy', 'workflow', 'protected', 'forbidden'],
        ['membership_roles', 'tenancy', 'pivot', 'allowed', 'allowed'],
    ]);
});

describe('organizations', function () {
    it('start pending, in Bangla, with optional location tracking', function () {
        // Arrange: a row with only what it needs (the helper makes active ones, as the app does)
        $id = DB::table('organizations')->insertGetId(['public_id' => strtolower((string) Str::ulid()), 'code' => 'ORG-NEW', 'name' => 'New', 'organization_type' => 'gas_vendor']);

        // Act
        $organization = DB::table('organizations')->find($id);

        // Assert
        expect([$organization->status, $organization->default_locale, $organization->location_tracking_policy])
            ->toBe(['pending', 'bn', 'optional']);
    });

    it('refuse a language GasFlow does not speak', function () {
        // Arrange
        $id = TestRecords::organization();

        // Act & Assert
        expect(fn () => DB::table('organizations')->where('id', $id)->update(['default_locale' => 'fr']))
            ->toThrow(QueryException::class, 'organizations_default_locale_foreign');
    });

    it('refuse an unknown organization type', function () {
        // Arrange
        $row = ['organization_type' => 'bank'];

        // Act & Assert
        expect(fn () => TestRecords::organization($row))->toThrow(QueryException::class, 'ck_organizations_type');
    });

    it('refuse an unknown location tracking policy', function () {
        // Arrange
        $row = ['location_tracking_policy' => 'always'];

        // Act & Assert
        expect(fn () => TestRecords::organization($row))->toThrow(QueryException::class, 'ck_organizations_location_tracking_policy');
    });

    it('are hidden, not removed, when deleted', function () {
        // Arrange
        $id = TestRecords::organization();

        // Act
        DB::table('organizations')->where('id', $id)->delete();

        // Assert
        expect(DB::table('organizations')->where('id', $id)->value('is_deleted'))->toBeTrue();
    });
});

describe('memberships', function () {
    it('keep their roles only in membership roles (D58 Q3)', function () {
        // Arrange: the identity migrations have run

        // Act
        $hasFreeTextRole = DB::table('information_schema.columns')
            ->where(['table_name' => 'organization_memberships', 'column_name' => 'membership_role'])
            ->exists();

        // Assert
        expect($hasFreeTextRole)->toBeFalse();
    });

    it('allow one membership per user and organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = User::factory()->create()->id;
        TestRecords::membership($organizationId, $userId);

        // Act & Assert
        expect(fn () => TestRecords::membership($organizationId, $userId))
            ->toThrow(QueryException::class, 'organization_memberships_organization_id_user_id_unique');
    });

    it('can never be deleted, only revoked', function () {
        // Arrange
        $membershipId = TestRecords::membership(TestRecords::organization(), User::factory()->create()->id);

        // Act & Assert
        expect(fn () => DB::transaction(fn () => DB::table('organization_memberships')->where('id', $membershipId)->delete()))
            ->toThrow(QueryException::class);
        expect(DB::table('organization_memberships')->where('id', $membershipId)->value('is_deleted'))->toBeFalse();
    });

    it('take organization roles', function () {
        // Arrange
        $membershipId = TestRecords::membership(TestRecords::organization(), User::factory()->create()->id);
        $roleId = TestRecords::role('organization');

        // Act
        DB::table('membership_roles')->insert(['membership_id' => $membershipId, 'role_id' => $roleId]);

        // Assert
        expect(DB::table('membership_roles')->where('membership_id', $membershipId)->pluck('role_id')->all())->toBe([$roleId]);
    });

    it('refuse a platform or building role', function (string $scope) {
        // Arrange
        $membershipId = TestRecords::membership(TestRecords::organization(), User::factory()->create()->id);
        $roleId = TestRecords::role($scope);

        // Act & Assert
        expect(fn () => DB::table('membership_roles')->insert(['membership_id' => $membershipId, 'role_id' => $roleId]))
            ->toThrow(QueryException::class, 'membership_roles only accepts organization-scoped roles');
    })->with(['platform', 'building']);
});

describe('platform roles', function () {
    it('are given to users', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        $roleId = TestRecords::role('platform');

        // Act
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => $roleId]);

        // Assert
        expect(DB::table('platform_user_roles')->where('user_id', $userId)->count())->toBe(1);
    });

    it('refuse an organization or building role', function (string $scope) {
        // Arrange
        $userId = User::factory()->create()->id;
        $roleId = TestRecords::role($scope);

        // Act & Assert
        expect(fn () => DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => $roleId]))
            ->toThrow(QueryException::class, 'platform_user_roles only accepts platform-scoped roles');
    })->with(['organization', 'building']);
});

describe('roles', function () {
    it('refuse an unknown scope', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();
        $row = ['code' => 'odd.role', 'name' => 'Odd', 'scope' => 'global'];

        // Act & Assert
        try {
            expect(fn () => $owner->table('roles')->insert($row))->toThrow(QueryException::class, 'ck_roles_scope');
        } finally {
            $owner->rollBack();
        }
    });

    it('lose a permission for good when it is taken away', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();
        $roleId = TestRecords::role('organization');
        $permissionId = (int) $owner->table('permissions')->insertGetId(['code' => 'test.permission']);
        $owner->table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);

        // Act
        $owner->table('role_permissions')->where(['role_id' => $roleId, 'permission_id' => $permissionId])->delete();

        // Assert
        try {
            expect($owner->table('role_permissions')->where('role_id', $roleId)->exists())->toBeFalse();
        } finally {
            $owner->rollBack();
        }
    });
});

describe('the RBAC catalogue (D62)', function () {
    it('is read at runtime', function (string $table) {
        // Arrange
        useAppRole();

        // Act
        $count = DB::table($table)->count();

        // Assert
        expect($count)->toBeGreaterThan(0);
    })->with(['roles', 'permissions']);

    it('is not written at runtime', function (string $connection, string $statement) {
        // Arrange
        $database = DB::connection($connection);

        // Act & Assert
        expect(fn () => $database->statement($statement))->toThrow(QueryException::class, 'permission denied for table');
    })->with(function () {
        $statements = [
            'add a role' => "insert into roles(code, name, scope) values ('organization.x', 'X', 'organization')",
            'rename a role' => "update roles set name = 'X' where code = 'organization.admin'",
            'remove a role' => "delete from roles where code = 'organization.admin'",
            'add a permission' => "insert into permissions(code) values ('x.y')",
            'reword a permission' => "update permissions set description = 'X' where code = 'ledger.post'",
            'grant a permission' => "insert into role_permissions(role_id, permission_id) select r.id, p.id from roles r, permissions p where r.code = 'organization.admin' and p.code = 'ledger.post'",
            'take a permission' => 'delete from role_permissions',
        ];
        foreach (['app' => 'pgsql', 'maintenance' => 'pgsql_maintenance'] as $role => $connection) {
            foreach ($statements as $name => $statement) {
                yield "{$role}: {$name}" => [$connection, $statement];
            }
        }
    });
});
