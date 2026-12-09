<?php

/**
 * LifecycleSchema::stampWhenStatus() and the generic trigger
 * lifecycle_guard_stamp_when_status() (D75-1, design V7.40), on the fixture
 * table: a lifecycle_test_tickets row's closed_at is stamped when it is
 * closed or dropped, and written once.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function newTestTicket(array $row = []): int
{
    return (int) DB::table('lifecycle_test_tickets')->insertGetId($row + ['note' => 'first']);
}

function ticketClosedAt(int $id): ?string
{
    return DB::table('lifecycle_test_tickets')->where('id', $id)->value('closed_at');
}

describe('a status stamp', function () {
    it('is filled when the row reaches a stamped status', function (string $status) {
        // Arrange
        $id = newTestTicket();

        // Act
        DB::table('lifecycle_test_tickets')->where('id', $id)->update(['status' => $status]);

        // Assert
        expect(ticketClosedAt($id))->not->toBeNull();
    })->with(['closed', 'dropped']);

    it('is filled when a row is written in a stamped status', function () {
        // Arrange: a ticket born closed

        // Act
        $id = newTestTicket(['status' => 'closed']);

        // Assert
        expect(ticketClosedAt($id))->not->toBeNull();
    });

    it('stays empty in another status', function () {
        // Arrange
        $id = newTestTicket();

        // Act
        DB::table('lifecycle_test_tickets')->where('id', $id)->update(['note' => 'second']);

        // Assert
        expect(ticketClosedAt($id))->toBeNull();
    });

    it('keeps the time the caller gives', function () {
        // Arrange
        $id = newTestTicket();

        // Act
        DB::table('lifecycle_test_tickets')->where('id', $id)->update(['status' => 'closed', 'closed_at' => '2026-01-02 03:04:05+00']);

        // Assert
        expect(ticketClosedAt($id))->toBe('2026-01-02 03:04:05+00');
    });

    it('is not emptied by a later change, written once', function () {
        // Arrange
        $id = newTestTicket(['status' => 'closed']);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_tickets')->where('id', $id)->update(['closed_at' => null]))
            ->toThrow(QueryException::class, 'closed_at is written once');
    });
});

describe('the stamp rule', function () {
    it('refuses a wrong table, column or status list', function (string $table, string $column, array $statuses, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::stampWhenStatus($table, $column, $statuses, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unregistered table' => ['nope', 'closed_at', ['closed'], 'Table nope is not registered in lifecycle_entities'],
        'not a time column' => ['lifecycle_test_tickets', 'note', ['closed'], 'Table lifecycle_test_tickets has no TIMESTAMPTZ or DATE column note'],
        'lifecycle column' => ['lifecycle_test_tickets', 'deleted_at', ['closed'], 'Lifecycle columns are stamped by the lifecycle rules: deleted_at'],
        'no status' => ['lifecycle_test_tickets', 'closed_at', [], 'Name at least one status for the stamp of lifecycle_test_tickets.closed_at'],
        'unknown status' => ['lifecycle_test_tickets', 'closed_at', ['shut'], 'Status shut is not defined for lifecycle_test_tickets'],
    ]);

    it('stamps a date column with the day', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        try {
            LifecycleSchema::stampWhenStatus('lifecycle_test_tickets', 'closed_on', ['dropped'], connection: 'pgsql_migrations');
            $id = $owner->table('lifecycle_test_tickets')->insertGetId(['note' => 'x']);

            // Act
            $owner->table('lifecycle_test_tickets')->where('id', $id)->update(['status' => 'dropped']);

            // Assert
            expect($owner->table('lifecycle_test_tickets')->where('id', $id)->value('closed_on'))->not->toBeNull();
        } finally {
            $owner->rollBack();
        }
    });

    it('is not open to the runtime role', function () {
        // Arrange: the app connection

        // Act & Assert
        expect(fn () => DB::select("select lifecycle_stamp_when_status('lifecycle_test_tickets', 'closed_at', '{closed}')"))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_stamp_when_status');
    });
});
