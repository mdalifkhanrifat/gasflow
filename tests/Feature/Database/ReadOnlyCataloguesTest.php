<?php

/**
 * Catalogues that name code are read at runtime and changed only by a
 * migration (owner decisions D62-1 and D73-1, design V7.30 and V7.36): the
 * status catalogue holds the workflow guards, so a bug in the application
 * cannot add a step or change what a status means.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

describe('the status catalogue (D73-1)', function () {
    it('is read at runtime', function (string $table) {
        // Arrange
        useAppRole();

        // Act
        $count = DB::table($table)->count();

        // Assert
        expect($count)->toBeGreaterThan(0);
    })->with(['status_definitions', 'status_transitions']);

    it('is not written by the runtime role', function (string $statement) {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => DB::statement($statement))->toThrow(QueryException::class, 'permission denied for table');
    })->with(readOnlyStatusStatements());

    it('is not written under the maintenance role', function (string $statement) {
        // Arrange
        $maintenance = DB::connection('pgsql_maintenance');

        // Act & Assert
        expect(fn () => $maintenance->statement($statement))->toThrow(QueryException::class, 'permission denied for table');
    })->with(readOnlyStatusStatements());
});

/**
 * @return array<string, string>
 */
function readOnlyStatusStatements(): array
{
    return [
        'add a status' => "insert into status_definitions(entity_name, code, label) values ('invoices', 'forgiven', 'Forgiven')",
        'change what a status means' => "update status_definitions set implies_active = false where entity_name = 'buildings' and code = 'active'",
        'remove a status' => "delete from status_definitions where entity_name = 'invoices' and code = 'void'",
        'add a workflow step' => "insert into status_transitions(entity_name, from_code, to_code) values ('invoices', 'void', 'paid')",
        'drop the permission of a step' => "update status_transitions set permission_code = null where permission_code = 'invoice.issue'",
        'remove a workflow step' => "delete from status_transitions where entity_name = 'invoices'",
    ];
}
