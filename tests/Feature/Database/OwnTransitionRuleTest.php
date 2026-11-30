<?php

/**
 * The generic rule LifecycleSchema::ownTransition() (owner decision D65-1,
 * design V7.32), on the fixture table: a lifecycle_test_offers row needs
 * organization.update to change, but its own user accepts it (offered ->
 * accepted, with accepted_at) without that permission, and nobody else does.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function newTestOffer(int $userId): int
{
    return (int) DB::table('lifecycle_test_offers')->insertGetId(['user_id' => $userId, 'note' => 'first']);
}

function offerStatus(int $id): string
{
    return (string) DB::table('lifecycle_test_offers')->where('id', $id)->value('status');
}

/**
 * A user of a new organization holding the given organization roles, working
 * in it under the runtime role.
 */
function workInOrganizationAs(?int $userId, string ...$roles): void
{
    $organizationId = TestRecords::organization();
    if ($userId !== null) {
        $membershipId = TestRecords::membership($organizationId, $userId);
        foreach ($roles as $role) {
            TestRecords::membershipRole($membershipId, $role);
        }
    }
    setDatabaseContext(['user_id' => $userId ?? '', 'organization_id' => $organizationId]);
    useAppRole();
}

describe('the own step', function () {
    it('is taken by the row\'s user without the permission', function () {
        // Arrange
        $userId = TestRecords::user();
        $id = newTestOffer($userId);
        workInOrganizationAs($userId);

        // Act
        DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'accepted', 'accepted_at' => now()]);

        // Assert
        expect(offerStatus($id))->toBe('accepted');
    });

    it('is not taken by anyone else, even with the permission', function () {
        // Arrange
        $id = newTestOffer(TestRecords::user());
        $adminId = TestRecords::user();
        workInOrganizationAs($adminId, 'organization.admin');

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'accepted']))
            ->toThrow(QueryException::class, "lifecycle_test_offers {$id}: offered -> accepted only by its own user (user {$adminId})");
    });

    it('is not taken without a user', function () {
        // Arrange
        $id = newTestOffer(TestRecords::user());
        workInOrganizationAs(null);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'accepted']))
            ->toThrow(QueryException::class, 'offered -> accepted only by its own user (user none)');
    });

    it('does not hand the row to another user', function () {
        // Arrange
        $userId = TestRecords::user();
        $id = newTestOffer($userId);
        $otherId = TestRecords::user();
        workInOrganizationAs($userId);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'accepted', 'user_id' => $otherId]))
            ->toThrow(QueryException::class, 'offered -> accepted only by its own user');
    });

    it('changes nothing but the status and its columns', function () {
        // Arrange
        $userId = TestRecords::user();
        $id = newTestOffer($userId);
        workInOrganizationAs($userId);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'accepted', 'note' => 'rewritten']))
            ->toThrow(QueryException::class, "lifecycle_test_offers {$id}: offered -> accepted changes only the status and accepted_at, not note");
    });

    it('is not skipped by inserting a row already accepted', function () {
        // Arrange
        $userId = TestRecords::user();
        workInOrganizationAs($userId, 'organization.admin');

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_offers')->insert(['user_id' => $userId, 'status' => 'accepted']))
            ->toThrow(QueryException::class, 'lifecycle_test_offers new row: starts as offered, only its user moves it to accepted');
    });

    it('passes with the maintenance override', function () {
        // Arrange
        $operator = DB::connection('pgsql_maintenance');
        $operator->beginTransaction();
        $operator->select("select set_config('app.maintenance_override', 'on', true), set_config('app.lifecycle_reason', ?, true)", ['Accepted on paper']);

        // Act
        $id = $operator->table('lifecycle_test_offers')->insertGetId(['user_id' => fixturePlatformAdminId(), 'status' => 'accepted']);

        // Assert
        try {
            expect($operator->table('lifecycle_test_offers')->where('id', $id)->value('status'))->toBe('accepted');
        } finally {
            $operator->rollBack();
        }
    });

    it('does not bind the BYPASSRLS test login', function () {
        // Arrange
        $id = newTestOffer(TestRecords::user());
        setDatabaseContext(['user_id' => '']);

        // Act
        DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'accepted', 'note' => 'fixture']);

        // Assert
        expect(offerStatus($id))->toBe('accepted');
    });
});

describe('other changes of the row', function () {
    it('still need the permission from the row\'s user', function () {
        // Arrange
        $userId = TestRecords::user();
        $id = newTestOffer($userId);
        workInOrganizationAs($userId);

        // Act & Assert
        expect(fn () => DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'declined']))
            ->toThrow(QueryException::class, "lifecycle_test_offers {$id}: update needs permission organization.update");
    });

    it('are made with the permission', function () {
        // Arrange
        $id = newTestOffer(TestRecords::user());
        workInOrganizationAs(TestRecords::user(), 'organization.admin');

        // Act
        DB::table('lifecycle_test_offers')->where('id', $id)->update(['status' => 'declined']);

        // Assert
        expect(offerStatus($id))->toBe('declined');
    });
});

describe('whether a change is the own step', function () {
    it('is answered yes for the context user\'s own step', function () {
        // Arrange
        setDatabaseContext(['user_id' => 7]);

        // Act
        $own = DB::scalar("select lifecycle_is_own_transition('lifecycle_test_offers', '{\"status\": \"offered\", \"user_id\": 7}', '{\"status\": \"accepted\", \"user_id\": 7}')");

        // Assert
        expect($own)->toBeTrue();
    });

    it('is answered no when the row ends with another user', function () {
        // Arrange
        setDatabaseContext(['user_id' => 7]);

        // Act
        $own = DB::scalar("select lifecycle_is_own_transition('lifecycle_test_offers', '{\"status\": \"offered\", \"user_id\": 7}', '{\"status\": \"accepted\", \"user_id\": 8}')");

        // Assert
        expect($own)->toBeFalse();
    });

    it('is answered no for a row of another user', function () {
        // Arrange
        setDatabaseContext(['user_id' => 7]);

        // Act
        $own = DB::scalar("select lifecycle_is_own_transition('lifecycle_test_offers', '{\"status\": \"offered\", \"user_id\": 8}', '{\"status\": \"accepted\", \"user_id\": 7}')");

        // Assert
        expect($own)->toBeFalse();
    });

    it('is answered no for a step that is not an own step', function () {
        // Arrange
        setDatabaseContext(['user_id' => 7]);

        // Act
        $own = DB::scalar("select lifecycle_is_own_transition('lifecycle_test_offers', '{\"status\": \"offered\", \"user_id\": 7}', '{\"status\": \"declined\", \"user_id\": 7}')");

        // Assert
        expect($own)->toBeFalse();
    });
});

describe('the rule', function () {
    it('records the step in the transition catalogue', function () {
        // Arrange: the fixture rule

        // Act
        $step = DB::table('status_transitions')->where(['entity_name' => 'lifecycle_test_offers', 'from_code' => 'offered', 'to_code' => 'accepted'])->first();

        // Assert
        expect($step->own_user_column)->toBe('user_id')
            ->and($step->own_columns)->toBe('{accepted_at}');
    });

    it('refuses wrong arguments', function (array $arguments, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::ownTransition(...$arguments, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unregistered table' => [['public_id_test_records', 'id', 'offered', 'accepted'], 'Table public_id_test_records is not registered in lifecycle_entities'],
        'unknown user column' => [['lifecycle_test_offers', 'nope', 'offered', 'accepted'], 'Table lifecycle_test_offers has no BIGINT column nope'],
        'text user column' => [['lifecycle_test_offers', 'note', 'offered', 'accepted'], 'Table lifecycle_test_offers has no BIGINT column note'],
        'unknown column' => [['lifecycle_test_offers', 'user_id', 'offered', 'accepted', ['nope']], 'Table lifecycle_test_offers lacks a column of {nope}'],
        'user column listed' => [['lifecycle_test_offers', 'user_id', 'offered', 'accepted', ['user_id']], 'The own step cannot change its user column user_id'],
        'undefined transition' => [['lifecycle_test_offers', 'user_id', 'accepted', 'offered'], 'Status transition accepted -> offered is not defined for lifecycle_test_offers'],
    ]);

    it('is replaced by calling it again', function () {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act
        LifecycleSchema::ownTransition('lifecycle_test_offers', 'user_id', from: 'offered', to: 'accepted', columns: ['note'], connection: 'pgsql_migrations');

        // Assert
        try {
            expect($owner->table('status_transitions')->where(['entity_name' => 'lifecycle_test_offers', 'to_code' => 'accepted'])->value('own_columns'))
                ->toBe('{note}');
        } finally {
            $owner->rollBack();
        }
    });

    it('is not open to the runtime role', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => DB::select("select lifecycle_own_transition('lifecycle_test_offers', 'user_id', 'offered', 'accepted')"))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_own_transition');
    });
});
