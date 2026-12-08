<?php

/**
 * The idle sweep expire_idle_access_sessions(idle) (D73-5, D74, V7.38): an
 * integrity task that expires every active session not seen for longer than
 * the idle time, across organizations and users, without a request context.
 */

use App\Services\Identity\IdleSessions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * An active session last seen the given number of minutes ago.
 */
function idleSessionSeenMinutesAgo(int $minutes, ?int $organizationId = null): int
{
    $seen = now()->subMinutes($minutes);

    return TestRecords::accessSession(overrides: [
        'organization_id' => $organizationId, 'started_at' => $seen, 'last_seen_at' => $seen,
    ]);
}

/**
 * Runs the sweep as the runtime role without a request context, as the
 * scheduler does, then reads again as the test login.
 */
function sweepIdleSessions(string $idle): int
{
    setDatabaseContext(['user_id' => '', 'organization_id' => '']);
    useAppRole();
    $expired = (int) DB::selectOne('select expire_idle_access_sessions(?::interval) as expired', [$idle])->expired;
    DB::statement('RESET ROLE');

    return $expired;
}

describe('the idle sweep', function () {
    it('expires a session not seen for longer than the idle time', function () {
        // Arrange
        $sessionId = idleSessionSeenMinutesAgo(121);

        // Act
        sweepIdleSessions('120 minutes');

        // Assert
        $session = DB::table('access_sessions')->where('id', $sessionId)->first(['status', 'ended_at', 'end_reason']);
        expect($session->status)->toBe('expired')
            ->and($session->end_reason)->toBe('expired')
            ->and($session->ended_at)->not->toBeNull();
    });

    it('leaves a session seen within the idle time', function () {
        // Arrange
        $sessionId = idleSessionSeenMinutesAgo(119);

        // Act
        sweepIdleSessions('120 minutes');

        // Assert
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('status'))->toBe('active');
    });

    it('follows the idle time it is given', function () {
        // Arrange
        $sessionId = idleSessionSeenMinutesAgo(31);

        // Act
        sweepIdleSessions('30 minutes');

        // Assert
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('status'))->toBe('expired');
    });

    it('reaches the sessions of every organization and user without a context', function () {
        // Arrange
        $first = idleSessionSeenMinutesAgo(200, TestRecords::organization());
        $second = idleSessionSeenMinutesAgo(200, TestRecords::organization());
        $none = idleSessionSeenMinutesAgo(200);

        // Act
        $expired = sweepIdleSessions('120 minutes');

        // Assert
        expect($expired)->toBe(3)
            ->and(DB::table('access_sessions')->whereIn('id', [$first, $second, $none])->where('status', 'expired')->count())->toBe(3);
    });

    it('leaves an ended session as it ended', function (string $status) {
        // Arrange
        $sessionId = TestRecords::accessSession(overrides: [
            'started_at' => now()->subHours(5), 'last_seen_at' => now()->subHours(5), 'status' => $status,
        ]);

        // Act
        $expired = sweepIdleSessions('120 minutes');

        // Assert
        expect($expired)->toBe(0)
            ->and(DB::table('access_sessions')->where('id', $sessionId)->value('status'))->toBe($status);
    })->with(['ended', 'revoked']);

    it('refuses an idle time under 15 minutes', function (?string $idle) {
        // Arrange
        idleSessionSeenMinutesAgo(20);

        // Act & Assert
        expect(fn () => DB::selectOne('select expire_idle_access_sessions(?::interval)', [$idle]))
            ->toThrow(QueryException::class, 'An idle access session expires after 15 minutes at the earliest');
    })->with(['14 minutes 59 seconds', null]);

    it('takes exactly 15 minutes', function () {
        // Arrange
        $sessionId = idleSessionSeenMinutesAgo(16);

        // Act
        sweepIdleSessions('15 minutes');

        // Assert
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('status'))->toBe('expired');
    });

    it('is not callable by the maintenance role', function () {
        // Act
        $allowed = DB::selectOne(
            "select has_function_privilege('gasflow_maintenance', 'expire_idle_access_sessions(interval)', 'EXECUTE') as allowed",
        )->allowed;

        // Assert
        expect($allowed)->toBeFalse();
    });
});

describe('identity:expire-idle-sessions', function () {
    it('expires the sessions idle longer than the configured time', function () {
        // Arrange
        config(['identity.idle_session_minutes' => 45]);
        $idle = idleSessionSeenMinutesAgo(46);
        $recent = idleSessionSeenMinutesAgo(44);

        // Act
        $this->artisan('identity:expire-idle-sessions')
            ->expectsOutputToContain('1 access session(s) idle for more than 45 minutes expired.')
            ->assertSuccessful();

        // Assert
        expect(DB::table('access_sessions')->whereIn('id', [$idle, $recent])->orderBy('id')->pluck('status')->all())
            ->toBe(['expired', 'active']);
    });

    it('takes another time from the operator', function () {
        // Arrange
        config(['identity.idle_session_minutes' => 120]);
        $sessionId = idleSessionSeenMinutesAgo(61);

        // Act
        $this->artisan('identity:expire-idle-sessions', ['--minutes' => '60'])->assertSuccessful();

        // Assert
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('status'))->toBe('expired');
    });

    it('reports a time the database refuses', function () {
        // Act & Assert
        $this->artisan('identity:expire-idle-sessions', ['--minutes' => '5'])
            ->expectsOutputToContain('An idle access session expires after 15 minutes at the earliest, not 00:05:00')
            ->assertFailed();
    });

    it('refuses minutes that are not a whole number', function () {
        // Act & Assert
        $this->artisan('identity:expire-idle-sessions', ['--minutes' => '1.5'])
            ->expectsOutputToContain('--minutes must be a whole number of minutes.')
            ->assertFailed();
    });

    it('reads the idle time from its one setting', function () {
        // Arrange
        config(['identity.idle_session_minutes' => 30]);

        // Act
        $minutes = app(IdleSessions::class)->minutes();

        // Assert
        expect($minutes)->toBe(30);
    });

    it('falls back to two hours without a setting', function () {
        // Arrange
        config(['identity.idle_session_minutes' => null]);

        // Act
        $minutes = app(IdleSessions::class)->minutes();

        // Assert
        expect($minutes)->toBe(120);
    });
});

describe('the idle sweep schedule', function () {
    it('runs every five minutes', function () {
        // Act
        Artisan::call('schedule:list');

        // Assert
        expect(Artisan::output())->toMatch('~\*/5\s+\* \* \* \*\s+php artisan identity:expire-idle-sessions~');
    });
});
