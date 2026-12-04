<?php

/**
 * The Profile page's own access: the password (Fortify, with the current one),
 * the user's open sessions and devices, and signing out elsewhere (a session
 * or a device revoked, the remember-me token renewed). Only the user's own
 * rows; the current session is left with sign-out.
 */

use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\TestRecords;

const ACCOUNT_PASSWORD = 'the current password 2026';

beforeEach(function () {
    $this->user = User::factory()->create(['password' => ACCOUNT_PASSWORD]);
    $this->currentDevice = TestRecords::userDevice($this->user->id);
    $this->currentSession = TestRecords::accessSession($this->user->id, ['user_device_id' => $this->currentDevice]);
    $this->otherDevice = TestRecords::userDevice($this->user->id);
    $this->otherSession = TestRecords::accessSession($this->user->id, ['user_device_id' => $this->otherDevice]);
});

function asAccountOwner(): void
{
    test()->actingAs(test()->user)->withSession([TrackedAccessSession::SESSION_KEY => [
        'id' => test()->currentSession, 'user_id' => test()->user->id, 'seen_at' => now()->getTimestamp(), 'device_id' => test()->currentDevice,
    ]]);
    useAppRole();
}

function deviceUuid(int $id): string
{
    DB::statement('RESET ROLE');
    $uuid = (string) DB::table('user_devices')->where('id', $id)->value('device_uuid');
    useAppRole();

    return $uuid;
}

describe('the password', function () {
    it('is changed with the current one', function () {
        // Arrange
        asAccountOwner();

        // Act
        $this->putJson('/api/v1/auth/user/password', [
            'current_password' => ACCOUNT_PASSWORD, 'password' => 'a brand new password 2026', 'password_confirmation' => 'a brand new password 2026',
        ])->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        expect(Hash::check('a brand new password 2026', (string) DB::table('users')->where('id', $this->user->id)->value('password')))->toBeTrue();
    });

    it('signs the user\'s other sessions out when changed', function () {
        // Arrange
        asAccountOwner();

        // Act
        $this->putJson('/api/v1/auth/user/password', [
            'current_password' => ACCOUNT_PASSWORD, 'password' => 'a brand new password 2026', 'password_confirmation' => 'a brand new password 2026',
        ])->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('access_sessions')->where('id', $this->otherSession)->value('status'))->toBe('revoked');
    });

    it('keeps this session open when changed', function () {
        // Arrange
        asAccountOwner();

        // Act
        $this->putJson('/api/v1/auth/user/password', [
            'current_password' => ACCOUNT_PASSWORD, 'password' => 'a brand new password 2026', 'password_confirmation' => 'a brand new password 2026',
        ])->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('access_sessions')->where('id', $this->currentSession)->value('status'))->toBe('active');
    });

    it('is not changed with a wrong current one', function () {
        // Arrange
        asAccountOwner();

        // Act
        $response = $this->putJson('/api/v1/auth/user/password', [
            'current_password' => 'wrong', 'password' => 'a brand new password 2026', 'password_confirmation' => 'a brand new password 2026',
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('current_password');
    });
});

describe('the sessions', function () {
    it('are the user\'s open ones, this one first', function () {
        // Arrange
        TestRecords::accessSession(User::factory()->create()->id);
        asAccountOwner();

        // Act
        $sessions = $this->getJson('/api/v1/me/sessions')->assertOk()->json('data');

        // Assert
        expect(array_map(fn ($session) => [$session['id'], $session['current']], $sessions))
            ->toBe([[$this->currentSession, true], [$this->otherSession, false]]);
    });

    it('are only the user\'s own, also for a member who sees the organization\'s', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $this->user->id), 'organization.vendor_staff');
        $colleague = TestRecords::member($organizationId);
        $colleagueId = (int) DB::table('organization_memberships')->where('id', $colleague)->value('user_id');
        TestRecords::accessSession($colleagueId, ['organization_id' => $organizationId]);
        $this->actingAs($this->user)->withSession([
            TrackedAccessSession::SESSION_KEY => ['id' => $this->currentSession, 'user_id' => $this->user->id, 'seen_at' => now()->getTimestamp()],
            TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null],
        ]);
        useAppRole();

        // Act
        $sessions = $this->getJson('/api/v1/me/sessions')->json('data');

        // Assert
        expect($sessions)->toHaveCount(2);
    });

    it('sign another one out', function () {
        // Arrange
        asAccountOwner();

        // Act
        $this->deleteJson("/api/v1/me/sessions/{$this->otherSession}")->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('access_sessions')->where('id', $this->otherSession)->value('status'))->toBe('revoked');
    });

    it('renew the remember-me token when one is signed out', function () {
        // Arrange
        $before = DB::table('users')->where('id', $this->user->id)->value('remember_token');
        asAccountOwner();

        // Act
        $this->deleteJson("/api/v1/me/sessions/{$this->otherSession}");

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('users')->where('id', $this->user->id)->value('remember_token'))->not->toBe($before);
    });

    it('leave this one to sign-out', function () {
        // Arrange
        asAccountOwner();

        // Act
        $response = $this->deleteJson("/api/v1/me/sessions/{$this->currentSession}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('session');
    });

    it('never reach another user\'s session', function () {
        // Arrange
        $foreign = TestRecords::accessSession(User::factory()->create()->id);
        $this->actingAs($this->user)->withSession([TrackedAccessSession::SESSION_KEY => [
            'id' => $this->currentSession, 'user_id' => $this->user->id, 'seen_at' => now()->getTimestamp(),
        ]]);

        // Act
        $response = $this->deleteJson("/api/v1/me/sessions/{$foreign}");

        // Assert
        $response->assertNotFound();
        expect(DB::table('access_sessions')->where('id', $foreign)->value('status'))->toBe('active');
    });
});

describe('the devices', function () {
    it('are the user\'s devices that are not revoked', function () {
        // Arrange
        TestRecords::userDevice(User::factory()->create()->id);
        asAccountOwner();

        // Act
        $devices = $this->getJson('/api/v1/me/devices')->assertOk()->json('data');

        // Assert
        expect($devices)->toHaveCount(2);
    });

    it('revoke another one with its sessions', function () {
        // Arrange
        $uuid = deviceUuid($this->otherDevice);
        asAccountOwner();

        // Act
        $this->deleteJson("/api/v1/me/devices/{$uuid}")->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        expect([DB::table('user_devices')->where('id', $this->otherDevice)->value('status'), DB::table('access_sessions')->where('id', $this->otherSession)->value('status')])
            ->toBe(['revoked', 'revoked']);
    });

    it('leave this one to sign-out', function () {
        // Arrange
        $uuid = deviceUuid($this->currentDevice);
        asAccountOwner();

        // Act
        $response = $this->deleteJson("/api/v1/me/devices/{$uuid}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('device');
    });

    it('never reach another user\'s device', function () {
        // Arrange
        $foreign = TestRecords::userDevice(User::factory()->create()->id);
        $uuid = (string) DB::table('user_devices')->where('id', $foreign)->value('device_uuid');
        $this->actingAs($this->user);

        // Act
        $response = $this->deleteJson("/api/v1/me/devices/{$uuid}");

        // Assert
        $response->assertNotFound();
        expect(DB::table('user_devices')->where('id', $foreign)->value('status'))->toBe('active');
    });
});
