<?php

/**
 * access_sessions and the live user counts (design V7.13; design SQL tests
 * 61, 62 and 64).
 */

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * @return object{active_users: int, active_sessions: int}|null
 */
function countRow(int $organizationId, ?string $clientType, ?string $deviceKind, ?string $city): ?object
{
    return DB::table('v_active_user_counts')
        ->where('organization_id', $organizationId)
        ->where(fn ($q) => $clientType === null ? $q->whereNull('client_type') : $q->where('client_type', $clientType))
        ->where(fn ($q) => $deviceKind === null ? $q->whereNull('device_kind') : $q->where('device_kind', $deviceKind))
        ->where(fn ($q) => $city === null ? $q->whereNull('city') : $q->where('city', $city))
        ->first();
}

describe('access sessions', function () {
    it('refuse a GPS latitude without a longitude', function () {
        // Arrange
        $row = ['geo_lat' => 23.7];

        // Act & Assert
        expect(fn () => TestRecords::accessSession(overrides: $row))->toThrow(QueryException::class, 'access_sessions_check');
    });

    it('need a reason when they end', function () {
        // Arrange
        $row = ['ended_at' => now()];

        // Act & Assert
        expect(fn () => TestRecords::accessSession(overrides: $row))->toThrow(QueryException::class, 'access_sessions_check1');
    });

    it('are stamped on every change made during them', function () {
        // Arrange
        $session = TestRecords::accessSession();
        setDatabaseContext(['session_id' => $session]);

        // Act
        $organizationId = TestRecords::organization();

        // Assert
        expect(DB::table('organizations')->where('id', $organizationId)->value('created_session_id'))->toBe($session);
    });

    it('refuse a change stamped with a session that does not exist', function () {
        // Arrange
        setDatabaseContext(['session_id' => 999999]);

        // Act & Assert
        expect(fn () => TestRecords::organization())->toThrow(QueryException::class, 'fk_organizations_created_session_id');
    });

    it('are not copied into the activity trail themselves', function () {
        // Arrange
        $userId = User::factory()->create()->id;

        // Act
        $session = TestRecords::accessSession($userId);

        // Assert
        expect(DB::table('data_change_logs')->where(['entity_name' => 'access_sessions', 'record_key' => (string) $session])->exists())
            ->toBeFalse();
    });
});

describe('the second factor of a session (D63)', function () {
    it('is none until one is passed', function () {
        // Arrange
        $session = TestRecords::accessSession();

        // Act
        $method = DB::table('access_sessions')->where('id', $session)->value('mfa_method');

        // Assert
        expect($method)->toBeNull();
    });

    it('records the method that was passed', function (string $method) {
        // Arrange
        $session = TestRecords::accessSession();

        // Act
        DB::table('access_sessions')->where('id', $session)->update(['mfa_method' => $method]);

        // Assert
        expect(DB::table('access_sessions')->where('id', $session)->value('mfa_method'))->toBe($method);
    })->with(['totp', 'recovery_code']);

    it('refuses another method', function () {
        // Arrange
        $session = TestRecords::accessSession();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $session)->update(['mfa_method' => 'sms']))
            ->toThrow(QueryException::class, 'ck_access_sessions_mfa_method');
    });

    it('is written once', function () {
        // Arrange
        $session = TestRecords::accessSession();
        DB::table('access_sessions')->where('id', $session)->update(['mfa_method' => 'recovery_code']);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $session)->update(['mfa_method' => 'totp']))
            ->toThrow(QueryException::class, 'mfa_method is written once');
    });
});

describe('the organization of a session (V7.29)', function () {
    it('may be one the user is an active member of', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = User::factory()->create()->id;
        TestRecords::membership($organizationId, $userId);

        // Act
        $sessionId = TestRecords::accessSession($userId, ['organization_id' => $organizationId]);

        // Assert
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('organization_id'))->toBe($organizationId);
    });

    it('refuses an organization the user is not a member of', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        $organizationId = TestRecords::organization();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->insert(['user_id' => $userId, 'client_type' => 'browser', 'organization_id' => $organizationId]))
            ->toThrow(QueryException::class, "User {$userId} does not work in organization {$organizationId}");
    });

    it('refuses a move into an organization the user is not a member of', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        $sessionId = TestRecords::accessSession($userId);
        $organizationId = TestRecords::organization();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]))
            ->toThrow(QueryException::class, 'does not work in organization');
    });

    it('refuses an organization whose membership is not active', function (string $change) {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = User::factory()->create()->id;
        $membershipId = TestRecords::membership($organizationId, $userId, $change === 'switched off' ? 'active' : $change);
        if ($change === 'switched off') {
            DB::table('organization_memberships')->where('id', $membershipId)->update(['is_active' => false]);
        }
        $sessionId = TestRecords::accessSession($userId);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]))
            ->toThrow(QueryException::class, 'does not work in organization');
    })->with(['invited', 'suspended', 'revoked', 'switched off']);

    it('refuses an organization next to the one the user is a member of', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        TestRecords::membership(TestRecords::organization(), $userId);
        $sessionId = TestRecords::accessSession($userId);
        $organizationId = TestRecords::organization();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]))
            ->toThrow(QueryException::class, 'does not work in organization');
    });

    it('refuses a membership of another user in the organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::member($organizationId);
        $sessionId = TestRecords::accessSession();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]))
            ->toThrow(QueryException::class, 'does not work in organization');
    });

    it('refuses handing a session in an organization to another user', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $sessionId = TestRecords::accessSession(overrides: ['organization_id' => $organizationId]);
        $otherId = User::factory()->create()->id;

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['user_id' => $otherId]))
            ->toThrow(QueryException::class, 'does not work in organization');
    });

    it('may be any organization for platform staff (a switch)', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::role('platform')]);
        $sessionId = TestRecords::accessSession($userId);
        $organizationId = TestRecords::organization();

        // Act
        $updated = DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]);

        // Assert
        expect($updated)->toBe(1);
    });

    it('is not open to a platform role that was switched off', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        DB::table('platform_user_roles')->insert(['user_id' => $userId, 'role_id' => TestRecords::role('platform')]);
        DB::table('platform_user_roles')->where('user_id', $userId)->update(['is_active' => false]);
        $sessionId = TestRecords::accessSession($userId);
        $organizationId = TestRecords::organization();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]))
            ->toThrow(QueryException::class, 'does not work in organization');
    });

    it('keeps an earlier organization after the membership ends', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = User::factory()->create()->id;
        $membershipId = TestRecords::membership($organizationId, $userId);
        $sessionId = TestRecords::accessSession($userId, ['organization_id' => $organizationId]);
        DB::table('organization_memberships')->where('id', $membershipId)->update(['status' => 'revoked']);

        // Act
        $updated = DB::table('access_sessions')->where('id', $sessionId)
            ->update(['organization_id' => $organizationId, 'last_seen_at' => now()->addMinute()]);

        // Assert
        expect($updated)->toBe(1);
    });

    it('lets the runtime role move its own session into its organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $userId = User::factory()->create()->id;
        TestRecords::membership($organizationId, $userId);
        $sessionId = TestRecords::accessSession($userId);
        setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);
        useAppRole();

        // Act
        $updated = DB::table('access_sessions')->where('id', $sessionId)->update(['organization_id' => $organizationId]);

        // Assert
        expect($updated)->toBe(1);
    });
});

describe('an ended session (D73-5, D74, V7.38)', function () {
    it('is inserted active only', function (string $status) {
        // Arrange
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->insert([
            'user_id' => $userId, 'client_type' => 'browser', 'status' => $status, 'ended_at' => now(), 'end_reason' => $status,
        ]))->toThrow(QueryException::class, "Status \"{$status}\" is not an initial status for access_sessions");
    })->with(['expired', 'revoked']);

    it('ends from active', function (string $status, string $reason) {
        // Arrange
        $sessionId = TestRecords::accessSession();

        // Act
        $changed = DB::table('access_sessions')->where('id', $sessionId)
            ->update(['status' => $status, 'ended_at' => now(), 'end_reason' => $reason]);

        // Assert
        expect($changed)->toBe(1);
    })->with([
        'signed out' => ['ended', 'logout'],
        'replaced' => ['ended', 'replaced'],
        'idle' => ['expired', 'expired'],
        'revoked' => ['revoked', 'revoked'],
    ]);

    it('never becomes active again', function (string $status) {
        // Arrange
        $sessionId = TestRecords::accessSession(overrides: ['status' => $status]);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)
            ->update(['status' => 'active', 'ended_at' => null, 'end_reason' => null]))
            ->toThrow(QueryException::class, "Status transition {$status} -> active is not allowed for access_sessions");
    })->with(['ended', 'expired', 'revoked']);

    it('does not move to another end', function () {
        // Arrange
        $sessionId = TestRecords::accessSession(overrides: ['status' => 'expired']);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)
            ->update(['status' => 'revoked', 'end_reason' => 'revoked']))
            ->toThrow(QueryException::class, 'Status transition expired -> revoked is not allowed for access_sessions');
    });

    it('keeps when it ended', function () {
        // Arrange
        $sessionId = TestRecords::accessSession(overrides: ['status' => 'ended']);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['ended_at' => now()->subDays(3)]))
            ->toThrow(QueryException::class, "access_sessions {$sessionId}: ended_at is written once");
    });

    it('keeps why it ended', function () {
        // Arrange
        $sessionId = TestRecords::accessSession(overrides: ['status' => 'ended']);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['end_reason' => 'replaced']))
            ->toThrow(QueryException::class, "access_sessions {$sessionId}: end_reason is written once");
    });

    it('keeps its last activity', function () {
        // Arrange
        $sessionId = TestRecords::accessSession(overrides: ['status' => 'ended']);

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['last_seen_at' => now()->addDay()]))
            ->toThrow(QueryException::class, "access_sessions {$sessionId} is ended: last_seen_at can no longer change");
    });

    it('records activity while it is active', function () {
        // Arrange
        $sessionId = TestRecords::accessSession();

        // Act
        $changed = DB::table('access_sessions')->where('id', $sessionId)->update(['last_seen_at' => now()->addMinute()]);

        // Assert
        expect($changed)->toBe(1);
    });

    it('refuses an end that disagrees with its status', function (string $status, ?string $reason) {
        // Arrange
        $sessionId = TestRecords::accessSession();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)
            ->update(['status' => $status, 'ended_at' => $reason === null ? null : now(), 'end_reason' => $reason]))
            ->toThrow(QueryException::class, 'ck_access_sessions_end_matches_status');
    })->with([
        'active with an end' => ['active', 'logout'],
        'ended without an end' => ['ended', null],
        'ended as revoked' => ['ended', 'revoked'],
        'ended as expired' => ['ended', 'expired'],
        'expired as signed out' => ['expired', 'logout'],
        'expired as revoked' => ['expired', 'revoked'],
        'revoked as expired' => ['revoked', 'expired'],
        'revoked as replaced' => ['revoked', 'replaced'],
    ]);
});

describe('row-level security', function () {
    it('shows a user their own sessions', function () {
        // Arrange
        $userId = User::factory()->create()->id;
        TestRecords::accessSession($userId, ['organization_id' => TestRecords::organization()]);
        setDatabaseContext(['user_id' => $userId]);
        useAppRole();

        // Act
        $visible = DB::table('access_sessions')->where('user_id', $userId)->count();

        // Assert
        expect($visible)->toBe(1);
    });

    it('hides the sessions of other users in other organizations', function () {
        // Arrange
        $other = User::factory()->create()->id;
        TestRecords::accessSession($other, ['organization_id' => TestRecords::organization()]);
        setDatabaseContext(['user_id' => User::factory()->create()->id, 'organization_id' => TestRecords::organization()]);
        useAppRole();

        // Act
        $visible = DB::table('access_sessions')->where('user_id', $other)->count();

        // Assert
        expect($visible)->toBe(0);
    });

    it('shows the organization\'s sessions to a holder of membership.view (D65)', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $member = TestRecords::user();
        TestRecords::membership($organizationId, $member);
        TestRecords::accessSession($member, ['organization_id' => $organizationId]);
        $admin = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $admin), 'organization.admin');
        setDatabaseContext(['user_id' => $admin, 'organization_id' => $organizationId]);
        useAppRole();

        // Act
        $visible = DB::table('access_sessions')->where('user_id', $member)->count();

        // Assert
        expect($visible)->toBe(1);
    });

    it('hides the organization\'s sessions from a member without membership.view (D65)', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $member = TestRecords::user();
        TestRecords::membership($organizationId, $member);
        TestRecords::accessSession($member, ['organization_id' => $organizationId]);
        $colleague = TestRecords::user();
        TestRecords::membership($organizationId, $colleague);
        setDatabaseContext(['user_id' => $colleague, 'organization_id' => $organizationId]);
        useAppRole();

        // Act
        $visible = DB::table('access_sessions')->where('user_id', $member)->count();

        // Assert
        expect($visible)->toBe(0);
    });

    it('lets nobody but its user change a session (D65)', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $member = TestRecords::user();
        TestRecords::membership($organizationId, $member);
        $sessionId = TestRecords::accessSession($member, ['organization_id' => $organizationId]);
        $admin = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $admin), 'organization.admin');
        setDatabaseContext(['user_id' => $admin, 'organization_id' => $organizationId]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('access_sessions')->where('id', $sessionId)->update(['status' => 'revoked']))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "access_sessions"');
    });

    it('lets its user end a session (D65)', function () {
        // Arrange
        $userId = TestRecords::user();
        $sessionId = TestRecords::accessSession($userId);
        setDatabaseContext(['user_id' => $userId]);
        useAppRole();

        // Act
        $changed = DB::table('access_sessions')->where('id', $sessionId)->update(['status' => 'revoked', 'ended_at' => now(), 'end_reason' => 'revoked']);

        // Assert
        expect($changed)->toBe(1);
    });
});

describe('live user counts', function () {
    beforeEach(function () {
        $this->organizationId = TestRecords::organization(['code' => 'ACT']);
        TestRecords::accessSession(overrides: ['organization_id' => $this->organizationId, 'client_type' => 'pwa', 'device_kind' => 'mobile', 'ip_city' => 'Dhaka']);
        TestRecords::accessSession(overrides: ['organization_id' => $this->organizationId, 'client_type' => 'browser', 'device_kind' => 'desktop', 'ip_city' => 'Dhaka']);
        TestRecords::accessSession(overrides: ['organization_id' => $this->organizationId, 'client_type' => 'browser', 'device_kind' => 'desktop', 'status' => 'ended']);
        setDatabaseContext(['organization_id' => $this->organizationId, 'user_id' => 0]);
    });

    it('counts active users by device kind', function () {
        // Arrange: one phone and one laptop are signed in, one laptop signed out

        // Act
        $mobile = countRow($this->organizationId, null, 'mobile', null);

        // Assert
        expect($mobile?->active_users)->toBe(1);
    });

    it('counts all active users of the organization', function () {
        // Arrange: one phone and one laptop are signed in, one laptop signed out

        // Act
        $total = countRow($this->organizationId, null, null, null);

        // Assert
        expect($total?->active_users)->toBe(2);
    });

    it('counts active users by city', function () {
        // Arrange: both signed-in sessions are in Dhaka

        // Act
        $dhaka = countRow($this->organizationId, null, null, 'Dhaka');

        // Assert
        expect($dhaka?->active_users)->toBe(2);
    });
});
