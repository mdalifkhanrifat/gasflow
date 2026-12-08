<?php

/**
 * Who is signed in to an organization (the Active users page, D73-5): the
 * open access sessions of the context organization and the figures above
 * them, for a holder of membership.view. Under row-level security and by the
 * application alone.
 */

use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Amina Admin', 'email' => 'amina@example.test']);
    TestRecords::membershipRole(TestRecords::membership($this->organizationId, $this->admin->id), 'organization.admin');
    $this->member = User::factory()->create(['name' => 'Babul Member', 'email' => 'babul@example.test']);
    TestRecords::membershipRole(TestRecords::membership($this->organizationId, $this->member->id), 'organization.vendor_staff');
});

/**
 * An open session of the user in the organization, last seen the given minutes ago.
 *
 * @param  array<string, mixed>  $overrides
 */
function activeUserSession(User $user, int $organizationId, int $seenMinutesAgo = 1, array $overrides = []): int
{
    $seen = now()->subMinutes($seenMinutesAgo);

    return TestRecords::accessSession($user->id, [
        'organization_id' => $organizationId, 'started_at' => $seen->copy()->subHour(), 'last_seen_at' => $seen, ...$overrides,
    ]);
}

dataset('active users layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

function viewActiveUsersAs(User $user, int $organizationId, bool $rowLevelSecurity = true): void
{
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * @return list<string> the user names of the listed sessions, in order
 */
function listedSessionUsers(string $query = ''): array
{
    return array_map(fn (array $row): string => $row['user']['name'], test()->getJson('/api/v1/tenancy/active-sessions'.$query)->assertOk()->json('data'));
}

describe('the list', function () {
    it('shows the open sessions of the organization with their users', function () {
        // Arrange
        activeUserSession($this->member, $this->organizationId, 3);
        activeUserSession($this->admin, $this->organizationId, 1);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $users = listedSessionUsers();

        // Assert
        expect($users)->toBe(['Amina Admin', 'Babul Member']);
    });

    it('describes where and how each one signed in', function () {
        // Arrange
        activeUserSession($this->member, $this->organizationId, overrides: [
            'client_type' => 'pwa', 'device_kind' => 'mobile', 'os_name' => 'Android', 'browser_name' => 'Chrome', 'ip_city' => 'Dhaka', 'ip_country' => 'BD',
        ]);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $row = $this->getJson('/api/v1/tenancy/active-sessions')->json('data.0');

        // Assert
        expect($row)->toMatchArray([
            'client_type' => 'pwa', 'device_kind' => 'mobile', 'os_name' => 'Android', 'browser_name' => 'Chrome', 'ip_city' => 'Dhaka', 'ip_country' => 'BD',
        ])->and($row['user'])->toBe(['id' => $this->member->public_id, 'name' => 'Babul Member', 'email' => 'babul@example.test']);
    });

    it('leaves out ended sessions', function (string $status) {
        // Arrange
        activeUserSession($this->member, $this->organizationId, overrides: ['status' => $status]);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $users = listedSessionUsers();

        // Assert
        expect($users)->toBe([]);
    })->with(['ended', 'expired', 'revoked']);

    it('leaves out the sessions of another organization', function (bool $rowLevelSecurity) {
        // Arrange
        $other = TestRecords::organization();
        activeUserSession(User::factory()->create(['name' => 'Other Org']), $other);
        activeUserSession($this->member, $this->organizationId);
        viewActiveUsersAs($this->admin, $this->organizationId, $rowLevelSecurity);

        // Act
        $users = listedSessionUsers();

        // Assert
        expect($users)->toBe(['Babul Member']);
    })->with('active users layers');

    it('leaves out a member\'s session in another organization', function (bool $rowLevelSecurity) {
        // Arrange
        $other = TestRecords::organization();
        activeUserSession($this->member, $other);
        viewActiveUsersAs($this->admin, $this->organizationId, $rowLevelSecurity);

        // Act
        $users = listedSessionUsers();

        // Assert
        expect($users)->toBe([]);
    })->with('active users layers');

    it('tells who is online now from who is idle', function () {
        // Arrange
        activeUserSession($this->admin, $this->organizationId, 14);
        activeUserSession($this->member, $this->organizationId, 16);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $rows = $this->getJson('/api/v1/tenancy/active-sessions')->json('data');

        // Assert
        expect(array_column($rows, 'online'))->toBe([true, false]);
    });

    it('marks the viewer\'s own session', function () {
        // Arrange
        $own = activeUserSession($this->admin, $this->organizationId);
        activeUserSession($this->member, $this->organizationId, 5);
        $this->withSession([TrackedAccessSession::SESSION_KEY => ['id' => $own, 'user_id' => $this->admin->id, 'seen_at' => now()->getTimestamp()]]);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $rows = $this->getJson('/api/v1/tenancy/active-sessions')->json('data');

        // Assert
        expect(array_column($rows, 'current'))->toBe([true, false]);
    });

    it('sorts by name when asked', function () {
        // Arrange: emails in the other order, so a sort on them is told apart
        DB::table('users')->where('id', $this->admin->id)->update(['email' => 'zz-amina@example.test']);
        activeUserSession($this->admin, $this->organizationId, 5);
        activeUserSession($this->member, $this->organizationId, 1);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $users = listedSessionUsers('?sort=-name');

        // Assert
        expect($users)->toBe(['Babul Member', 'Amina Admin']);
    });

    it('is searched by email and city', function (string $search) {
        // Arrange
        activeUserSession($this->admin, $this->organizationId, overrides: ['ip_city' => 'Chattogram']);
        activeUserSession($this->member, $this->organizationId, overrides: ['ip_city' => 'Dhaka']);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $users = listedSessionUsers('?search='.$search);

        // Assert
        expect($users)->toBe(['Babul Member']);
    })->with(['babul@', 'dhaka']);

    it('is filtered by device kind', function () {
        // Arrange
        activeUserSession($this->admin, $this->organizationId, overrides: ['device_kind' => 'desktop']);
        activeUserSession($this->member, $this->organizationId, overrides: ['device_kind' => 'mobile']);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $users = listedSessionUsers('?filter[device_kind]=mobile');

        // Assert
        expect($users)->toBe(['Babul Member']);
    });

    it('is refused without membership.view', function () {
        // Arrange
        $plain = User::factory()->create();
        TestRecords::membership($this->organizationId, $plain->id);
        viewActiveUsersAs($plain, $this->organizationId);

        // Act
        $response = $this->getJson('/api/v1/tenancy/active-sessions');

        // Assert
        $response->assertForbidden();
    });

    it('is refused without a chosen organization', function () {
        // Arrange: a member of two organizations who has chosen neither
        TestRecords::membership(TestRecords::organization(), $this->admin->id);
        $this->actingAs($this->admin);
        useAppRole();

        // Act
        $response = $this->getJson('/api/v1/tenancy/active-sessions');

        // Assert
        $response->assertForbidden();
    });
});

describe('the figures', function () {
    it('count the open sessions, the users online now and their devices', function () {
        // Arrange
        activeUserSession($this->admin, $this->organizationId, 1, ['device_kind' => 'desktop']);
        activeUserSession($this->admin, $this->organizationId, 2, ['device_kind' => 'mobile']);
        activeUserSession($this->admin, $this->organizationId, 4, ['device_kind' => 'mobile']);
        activeUserSession($this->member, $this->organizationId, 3, ['device_kind' => 'mobile']);
        activeUserSession($this->member, $this->organizationId, 40, ['device_kind' => 'tablet']);
        activeUserSession($this->member, $this->organizationId, 1, ['status' => 'ended']);
        activeUserSession(User::factory()->create(), TestRecords::organization(), 1);
        viewActiveUsersAs($this->admin, $this->organizationId);

        // Act
        $figures = $this->getJson('/api/v1/tenancy/active-session-counts')->assertOk()->json('data');

        // Assert
        expect($figures)->toBe([
            'open_sessions' => 5,
            'online_sessions' => 4,
            'online_users' => 2,
            'online_minutes' => 15,
            'devices' => ['desktop' => 1, 'mobile' => 2],
        ]);
    });

    it('leave out another organization by the application alone', function () {
        // Arrange
        activeUserSession(User::factory()->create(), TestRecords::organization(), 1);
        viewActiveUsersAs($this->admin, $this->organizationId, rowLevelSecurity: false);

        // Act
        $figures = $this->getJson('/api/v1/tenancy/active-session-counts')->json('data');

        // Assert
        expect([$figures['open_sessions'], $figures['online_users']])->toBe([0, 0]);
    });

    it('are refused without membership.view', function () {
        // Arrange
        $plain = User::factory()->create();
        TestRecords::membership($this->organizationId, $plain->id);
        viewActiveUsersAs($plain, $this->organizationId);

        // Act
        $response = $this->getJson('/api/v1/tenancy/active-session-counts');

        // Assert
        $response->assertForbidden();
    });
});
