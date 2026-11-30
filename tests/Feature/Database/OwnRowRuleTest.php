<?php

/**
 * The generic rule LifecycleSchema::ownRowOnly() (owner decision D65-3,
 * design V7.32), on the fixture table: a lifecycle_test_profiles row is
 * changed and removed only by the user it belongs to.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function newTestProfile(int $ownerId): int
{
    return (int) DB::table('lifecycle_test_profiles')->insertGetId(['owner_user_id' => $ownerId, 'note' => 'first']);
}

function workAsUser(?int $userId): void
{
    setDatabaseContext(['user_id' => $userId ?? '']);
    useAppRole();
}

describe('a row under the rule', function () {
    it('is changed by its own user', function () {
        // Arrange
        $ownerId = TestRecords::user();
        $id = newTestProfile($ownerId);
        workAsUser($ownerId);

        // Act
        DB::table('lifecycle_test_profiles')->where('id', $id)->update(['note' => 'mine']);

        // Assert
        expect(DB::table('lifecycle_test_profiles')->where('id', $id)->value('note'))->toBe('mine');
    });

    it('is not changed by another user', function () {
        // Arrange
        $id = newTestProfile(TestRecords::user());
        $otherId = TestRecords::user();
        workAsUser($otherId);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_profiles')->where('id', $id)->update(['note' => 'taken']))
            ->toThrow(QueryException::class, "lifecycle_test_profiles {$id}: update only by its own user (user {$otherId})");
    });

    it('is not changed without a user', function () {
        // Arrange
        $id = newTestProfile(TestRecords::user());
        workAsUser(null);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_profiles')->where('id', $id)->update(['note' => 'taken']))
            ->toThrow(QueryException::class, "lifecycle_test_profiles {$id}: update only by its own user (user none)");
    });

    it('is not handed to another user by its own user', function () {
        // Arrange
        $ownerId = TestRecords::user();
        $id = newTestProfile($ownerId);
        $otherId = TestRecords::user();
        workAsUser($ownerId);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_profiles')->where('id', $id)->update(['owner_user_id' => $otherId]))
            ->toThrow(QueryException::class, 'update only by its own user');
    });

    it('is removed by its own user', function () {
        // Arrange
        $ownerId = TestRecords::user();
        $id = newTestProfile($ownerId);
        workAsUser($ownerId);

        // Act
        DB::table('lifecycle_test_profiles')->where('id', $id)->delete();

        // Assert
        expect(DB::table('lifecycle_test_profiles')->where('id', $id)->exists())->toBeFalse();
    });

    it('is not removed by another user', function () {
        // Arrange
        $id = newTestProfile(TestRecords::user());
        workAsUser(TestRecords::user());

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_profiles')->where('id', $id)->delete())
            ->toThrow(QueryException::class, "lifecycle_test_profiles {$id}: delete only by its own user");
    });

    it('is added by anyone (the rule covers changes)', function () {
        // Arrange
        $ownerId = TestRecords::user();
        workAsUser(TestRecords::user());

        // Act
        DB::table('lifecycle_test_profiles')->insert(['owner_user_id' => $ownerId]);

        // Assert
        expect(DB::table('lifecycle_test_profiles')->where('owner_user_id', $ownerId)->exists())->toBeTrue();
    });

    it('is changed by anyone with the maintenance override', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $operator->table('lifecycle_test_profiles')->insert(['owner_user_id' => fixturePlatformAdminId()]);
        $operator->select("select set_config('app.maintenance_override', 'on', true), set_config('app.lifecycle_reason', ?, true)", ['Fix a typo']);

        // Act
        $changed = $operator->table('lifecycle_test_profiles')->update(['note' => 'fixed']);

        // Assert
        try {
            expect($changed)->toBe(1);
        } finally {
            $operator->rollBack();
        }
    });

    it('binds the maintenance role without the override', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $operator->table('lifecycle_test_profiles')->insert(['owner_user_id' => fixturePlatformAdminId()]);

        // Act & Assert
        try {
            expect(fn () => $operator->table('lifecycle_test_profiles')->update(['note' => 'taken']))
                ->toThrow(QueryException::class, 'update only by its own user (user none)');
        } finally {
            $operator->rollBack();
        }
    });

    it('does not bind the BYPASSRLS test login', function () {
        // Arrange
        $id = newTestProfile(TestRecords::user());
        setDatabaseContext(['user_id' => '']);

        // Act
        DB::table('lifecycle_test_profiles')->where('id', $id)->update(['note' => 'fixture']);

        // Assert
        expect(DB::table('lifecycle_test_profiles')->where('id', $id)->value('note'))->toBe('fixture');
    });
});

describe('the rule', function () {
    it('refuses wrong arguments', function (array $arguments, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::ownRowOnly(...$arguments, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unregistered table' => [['public_id_test_records', 'id', ['UPDATE']], 'Table public_id_test_records is not registered in lifecycle_entities'],
        'unknown column' => [['lifecycle_test_profiles', 'nope', ['UPDATE']], 'Table lifecycle_test_profiles has no BIGINT column nope'],
        'text column' => [['lifecycle_test_profiles', 'note', ['UPDATE']], 'Table lifecycle_test_profiles has no BIGINT column note'],
        'no operation' => [['lifecycle_test_profiles', 'owner_user_id', []], 'Operations must be UPDATE or DELETE'],
        'insert' => [['lifecycle_test_profiles', 'owner_user_id', ['INSERT']], 'Operations must be UPDATE or DELETE'],
    ]);

    it('is replaced by calling it again', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act
        LifecycleSchema::ownRowOnly('lifecycle_test_profiles', 'owner_user_id', ['DELETE'], 'pgsql_migrations');

        // Assert
        try {
            $events = $owner->scalar("select tgtype from pg_trigger where tgname = 'trg_lifecycle_test_profiles_own_row'");
            expect($events & 16)->toBe(0)->and($events & 8)->toBe(8);
        } finally {
            $owner->rollBack();
        }
    });

    it('is not open to the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => DB::select("select lifecycle_own_row_only('lifecycle_test_profiles', 'owner_user_id', '{UPDATE}')"))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_own_row_only');
    });
});
