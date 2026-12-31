<?php

/**
 * Switching push messages on and off for a device (7I-2): only the user's
 * own registered device, only addresses of known push services, and off again
 * at sign-out.
 */

use App\Actions\Identity\RevokeAccess;
use App\Models\Identity\AccessSession;
use App\Models\Identity\UserDevice;
use App\Models\User;
use App\Services\Notifications\PushSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\PushService;

const PUSH_DEVICE = '7a0e5b51-0c39-4c5e-8a52-0d3f5a2f9b11';
const OTHER_PUSH_DEVICE = '7a0e5b51-0c39-4c5e-8a52-0d3f5a2f9b22';

/** A signed-in user with a registered device, on the runtime role. */
function pushUser(): User
{
    $user = User::factory()->create();
    useAppRole();
    test()->actingAs($user);
    registerForPush(PUSH_DEVICE);

    return $user;
}

function registerForPush(string $uuid): void
{
    test()->putJson("/api/v1/devices/{$uuid}", ['client_type' => 'pwa', 'platform' => 'android'])->assertCreated();
}

function switchPushOn(?PushSubscription $subscription = null, string $uuid = PUSH_DEVICE): TestResponse
{
    return test()->putJson("/api/v1/devices/{$uuid}/push", PushService::body($subscription ?? PushService::subscription()));
}

/** Where the device's messages go, read past row-level security. */
function pushAddress(string $uuid = PUSH_DEVICE): ?string
{
    DB::statement('RESET ROLE');

    return UserDevice::query()->where('device_uuid', $uuid)->sole()->pushSubscription()?->endpoint;
}

beforeEach(fn () => PushService::answering());

describe('the key', function () {
    it('is given to a signed-in user', function () {
        // Arrange
        pushUser();

        // Act
        $response = $this->getJson('/api/v1/push-key');

        // Assert
        $response->assertOk()->assertExactJson(['data' => ['public_key' => config('push.public_key')]]);
    });

    it('is empty while push is not set up', function () {
        // Arrange
        pushUser();
        config(['push.private_key' => null]);

        // Act
        $response = $this->getJson('/api/v1/push-key');

        // Assert
        $response->assertOk()->assertExactJson(['data' => ['public_key' => null]]);
    });
});

describe('switching on', function () {
    it('keeps the subscription of the own device', function () {
        // Arrange
        pushUser();

        // Act
        $response = switchPushOn(PushService::subscription('https://web.push.apple.com/abc'));

        // Assert
        $response->assertOk()->assertJsonPath('data.push', true);
        expect(pushAddress())->toBe('https://web.push.apple.com/abc');
    });

    it('keeps it encrypted and out of every answer', function () {
        // Arrange
        pushUser();

        // Act
        $response = switchPushOn(PushService::subscription('https://fcm.googleapis.com/fcm/send/secret'));

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('user_devices')->where('device_uuid', PUSH_DEVICE)->value('push_token_encrypted'))->not->toContain('secret')
            ->and($response->getContent())->not->toContain('secret');
    });

    it('replaces the earlier subscription', function () {
        // Arrange
        pushUser();
        switchPushOn(PushService::subscription('https://fcm.googleapis.com/fcm/send/old'));

        // Act
        switchPushOn(PushService::subscription('https://fcm.googleapis.com/fcm/send/new'))->assertOk();

        // Assert
        expect(pushAddress())->toBe('https://fcm.googleapis.com/fcm/send/new');
    });

    it('takes the same subscription off an earlier registration of the browser', function () {
        // Arrange
        pushUser();
        registerForPush(OTHER_PUSH_DEVICE);
        $subscription = PushService::subscription();
        switchPushOn($subscription);

        // Act
        switchPushOn($subscription, OTHER_PUSH_DEVICE)->assertOk();

        // Assert
        expect([pushAddress(), pushAddress(OTHER_PUSH_DEVICE)])->toBe([null, $subscription->endpoint]);
    });

    it('refuses an address that is not of a known push service', function (string $endpoint) {
        // Arrange
        pushUser();

        // Act
        $response = switchPushOn(PushService::subscription($endpoint));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrorFor('endpoint');
    })->with([
        'inside the network' => ['https://redis:6379/'],
        'this machine' => ['https://127.0.0.1/'],
        'not https' => ['http://fcm.googleapis.com/fcm/send/x'],
        'another port' => ['https://fcm.googleapis.com:8443/x'],
        'a user in front' => ['https://fcm.googleapis.com@evil.test/x'],
        'a host that only ends alike' => ['https://evilfcm.googleapis.com/x'],
        'a known host in front' => ['https://web.push.apple.com.evil.test/x'],
        'no address' => ['fcm.googleapis.com'],
    ]);

    it('refuses keys that cannot encrypt', function (string $key, string $value) {
        // Arrange
        pushUser();
        $body = PushService::body(PushService::subscription());
        $body['keys'][$key] = $value;

        // Act
        $response = $this->putJson('/api/v1/devices/'.PUSH_DEVICE.'/push', $body);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrorFor("keys.{$key}");
    })->with([
        'too short a public key' => ['p256dh', 'BAAA'],
        'a public key that is no point of the curve' => ['p256dh', 'B'.str_repeat('A', 86)],
        'too short a secret' => ['auth', 'AAAA'],
    ]);

    it('refuses while push is not set up', function () {
        // Arrange
        pushUser();
        config(['push.public_key' => null]);

        // Act
        $response = switchPushOn();

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrorFor('endpoint');
    });

    it('does not find the device of another user', function () {
        // Arrange
        $other = User::factory()->create();
        pushUser();
        $this->actingAs($other);

        // Act
        $response = switchPushOn();

        // Assert
        $response->assertNotFound();
        expect(pushAddress())->toBeNull();
    });

    it('does not find a revoked device', function () {
        // Arrange
        pushUser();
        DB::table('user_devices')->where('device_uuid', PUSH_DEVICE)->update(['status' => 'revoked']);

        // Act
        $response = switchPushOn();

        // Assert
        $response->assertNotFound();
    });

    it('needs a signed-in user', function () {
        // Arrange
        $body = PushService::body(PushService::subscription());

        // Act
        $response = $this->putJson('/api/v1/devices/'.PUSH_DEVICE.'/push', $body);

        // Assert
        $response->assertUnauthorized();
    });
});

describe('switching off', function () {
    it('forgets the subscription', function () {
        // Arrange
        pushUser();
        switchPushOn();

        // Act
        $response = $this->deleteJson('/api/v1/devices/'.PUSH_DEVICE.'/push');

        // Assert
        $response->assertNoContent();
        expect(pushAddress())->toBeNull();
    });

    it('is fine when it was off', function () {
        // Arrange
        pushUser();

        // Act
        $response = $this->deleteJson('/api/v1/devices/'.PUSH_DEVICE.'/push');

        // Assert
        $response->assertNoContent();
    });
});

describe('signing out', function () {
    /** Signs in as the app does and switches push on. */
    function signInWithPush(): User
    {
        $user = User::factory()->create();
        useAppRole();
        test()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        registerForPush(PUSH_DEVICE);
        switchPushOn()->assertOk();

        return $user;
    }

    it('stops the messages of that device', function () {
        // Arrange
        signInWithPush();

        // Act
        $this->postJson('/api/v1/auth/logout')->assertNoContent();

        // Assert
        expect(pushAddress())->toBeNull();
    });

    it('stops them when that session is ended from another device', function () {
        // Arrange
        $user = signInWithPush();
        $sessionId = (int) DB::table('access_sessions')->where('user_id', $user->id)->value('id');

        // Act
        app(RevokeAccess::class)->session($user, $sessionId, null);

        // Assert
        expect(pushAddress())->toBeNull();
    });

    it('leaves them on when the session only timed out', function () {
        // Arrange
        $user = signInWithPush();
        $session = AccessSession::query()->where('user_id', $user->id)->sole();

        // Act
        $session->forceFill(['status' => 'expired', 'ended_at' => now(), 'end_reason' => 'expired'])->save();

        // Assert
        expect(pushAddress())->not->toBeNull();
    });
});

describe('making the keys', function () {
    it('prints a pair for the .env file', function () {
        // Arrange
        config(['push.public_key' => null]);

        // Act
        $command = $this->artisan('push:keys');

        // Assert
        $command->expectsOutputToContain('VAPID_PUBLIC_KEY=')->doesntExpectOutputToContain('switch notices on again')->assertSuccessful();
    });

    it('warns when there are keys already', function () {
        // Arrange
        config(['push.public_key' => 'in use']);

        // Act
        $command = $this->artisan('push:keys');

        // Assert
        $command->expectsOutputToContain('switch notices on again')->assertSuccessful();
    });
});
