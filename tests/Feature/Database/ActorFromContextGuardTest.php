<?php

/**
 * LifecycleSchema::actorFromContext() and the generic trigger
 * lifecycle_guard_actor_from_context() (D61-3, design V7.29), on the fixture
 * table: a lifecycle_test_approvals row's approver comes from app.user_id.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * @param  array<string, mixed>  $row
 */
function newTestApproval(array $row = []): int
{
    return (int) DB::table('lifecycle_test_approvals')->insertGetId($row + ['note' => 'first']);
}

function approverOf(int $id): ?int
{
    return DB::table('lifecycle_test_approvals')->where('id', $id)->value('approved_by');
}

describe('a "done by" column', function () {
    it('is filled with the current user when left empty', function () {
        // Arrange
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act
        $id = newTestApproval();

        // Assert
        expect(approverOf($id))->toBe($userId);
    });

    it('accepts the current user', function () {
        // Arrange
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act
        $id = newTestApproval(['approved_by' => $userId]);

        // Assert
        expect(approverOf($id))->toBe($userId);
    });

    it('refuses another user', function () {
        // Arrange
        $userId = TestRecords::user();
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act & Assert
        expect(fn () => newTestApproval(['approved_by' => $otherId]))
            ->toThrow(QueryException::class, "lifecycle_test_approvals new row: approved_by must be the current user ({$userId}), not user {$otherId}");
    });

    it('refuses any user without a user context', function () {
        // Arrange
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => '']);

        // Act & Assert
        expect(fn () => newTestApproval(['approved_by' => $otherId]))
            ->toThrow(QueryException::class, "approved_by must be the current user (none), not user {$otherId}");
    });

    it('stays empty without a user context', function () {
        // Arrange
        setDatabaseContext(['user_id' => '']);

        // Act
        $id = newTestApproval();

        // Assert
        expect(approverOf($id))->toBeNull();
    });

    it('may be set to the current user later', function () {
        // Arrange
        setDatabaseContext(['user_id' => '']);
        $id = newTestApproval();
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act
        DB::table('lifecycle_test_approvals')->where('id', $id)->update(['approved_by' => $userId]);

        // Assert
        expect(approverOf($id))->toBe($userId);
    });

    it('refuses another user later', function () {
        // Arrange
        setDatabaseContext(['user_id' => '']);
        $id = newTestApproval();
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => TestRecords::user()]);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_approvals')->where('id', $id)->update(['approved_by' => $otherId]))
            ->toThrow(QueryException::class, "lifecycle_test_approvals {$id}: approved_by must be the current user");
    });

    it('keeps an earlier approver when someone else edits the row', function () {
        // Arrange
        $approverId = TestRecords::user();
        setDatabaseContext(['user_id' => $approverId]);
        $id = newTestApproval();
        setDatabaseContext(['user_id' => TestRecords::user()]);

        // Act
        DB::table('lifecycle_test_approvals')->where('id', $id)->update(['note' => 'second', 'approved_by' => $approverId]);

        // Assert
        expect(approverOf($id))->toBe($approverId);
    });

    it('may be cleared', function () {
        // Arrange
        setDatabaseContext(['user_id' => TestRecords::user()]);
        $id = newTestApproval();

        // Act
        DB::table('lifecycle_test_approvals')->where('id', $id)->update(['approved_by' => null]);

        // Assert
        expect(approverOf($id))->toBeNull();
    });

    it('lets the maintenance override name another user', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $otherId = (int) $operator->table('users')->value('id');
        $operator->select("select set_config('app.maintenance_override', 'on', true), set_config('app.lifecycle_reason', ?, true)", ['Approved on paper']);

        // Act
        $id = $operator->table('lifecycle_test_approvals')->insertGetId(['approved_by' => $otherId]);

        // Assert
        expect($operator->table('lifecycle_test_approvals')->where('id', $id)->value('approved_by'))->toBe($otherId);
        $operator->rollBack();
    });
});

describe('the rule', function () {
    it('refuses an unknown or lifecycle column', function (string $column, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::actorFromContext('lifecycle_test_approvals', $column, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unknown' => ['nope', 'Table lifecycle_test_approvals has no BIGINT column nope'],
        'not an id' => ['note', 'Table lifecycle_test_approvals has no BIGINT column note'],
        'lifecycle' => ['created_by', 'Lifecycle columns are stamped by the lifecycle rules: created_by'],
    ]);

    it('refuses a table outside the lifecycle registry', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::actorFromContext('public_id_test_records', 'id', connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, 'Table public_id_test_records is not registered in lifecycle_entities');
        } finally {
            $owner->rollBack();
        }
    });

    it('is not open to the runtime role', function () {
        // Arrange: the app connection

        // Act & Assert
        expect(fn () => DB::select("select lifecycle_actor_from_context('lifecycle_test_approvals', 'approved_by')"))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_actor_from_context');
    });
});
