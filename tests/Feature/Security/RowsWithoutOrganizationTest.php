<?php

/**
 * Rows without an organization belong to their user, not to everyone without
 * an organization context (owner decision D60, design V7.28).
 */

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * Two users; the second one changes its own device (a trail row without an
 * organization, in data_change_logs and status_change_logs), then the runtime
 * role for the rest of the test.
 *
 * @return array{int, int}
 */
function usersWithAnOwnTrail(): array
{
    $viewer = User::factory()->create()->id;
    $actor = User::factory()->create()->id;
    $device = TestRecords::userDevice($actor);
    useAppRole();
    setDatabaseContext(['user_id' => $actor]);
    DB::table('user_devices')->where('id', $device)->update(['device_name' => 'Rahim phone', 'status' => 'inactive']);

    return [$viewer, $actor];
}

describe('access sessions without an organization', function () {
    it('are hidden from another user', function () {
        // Arrange
        $viewer = User::factory()->create()->id;
        $owner = User::factory()->create()->id;
        TestRecords::accessSession($owner, ['ip_city' => 'Dhaka']);
        useAppRole();
        setDatabaseContext(['user_id' => $viewer]);

        // Act
        $seen = DB::table('access_sessions')->where('user_id', $owner)->count();

        // Assert
        expect($seen)->toBe(0);
    });

    it('stay visible to their own user', function () {
        // Arrange
        $owner = User::factory()->create()->id;
        TestRecords::accessSession($owner);
        useAppRole();
        setDatabaseContext(['user_id' => $owner]);

        // Act
        $seen = DB::table('access_sessions')->where('user_id', $owner)->count();

        // Assert
        expect($seen)->toBe(1);
    });

    it('cannot be written for another user', function () {
        // Arrange
        $viewer = User::factory()->create()->id;
        $owner = User::factory()->create()->id;
        useAppRole();
        setDatabaseContext(['user_id' => $viewer]);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->insert(['user_id' => $owner, 'client_type' => 'browser']))
            ->toThrow(QueryException::class, 'row-level security policy');
    });
});

describe('trail rows without an organization', function () {
    it('are hidden from another user', function (string $trail) {
        // Arrange
        [$viewer, $actor] = usersWithAnOwnTrail();
        setDatabaseContext(['user_id' => $viewer]);

        // Act
        $seen = DB::table($trail)->where('actor_user_id', $actor)->count();

        // Assert
        expect($seen)->toBe(0);
    })->with(['data_change_logs', 'status_change_logs']);

    it('stay visible to their actor', function (string $trail) {
        // Arrange
        [, $actor] = usersWithAnOwnTrail();

        // Act
        $seen = DB::table($trail)->where('actor_user_id', $actor)->where('entity_name', 'user_devices')->count();

        // Assert
        expect($seen)->toBeGreaterThan(0);
    })->with(['data_change_logs', 'status_change_logs']);

    it('stay visible to a platform super admin', function (string $trail) {
        // Arrange
        [, $actor] = usersWithAnOwnTrail();
        setDatabaseContext(['user_id' => fixturePlatformAdminId()]);

        // Act
        $seen = DB::table($trail)->where('actor_user_id', $actor)->where('entity_name', 'user_devices')->count();

        // Assert
        expect($seen)->toBeGreaterThan(0);
    })->with(['data_change_logs', 'status_change_logs']);
});
