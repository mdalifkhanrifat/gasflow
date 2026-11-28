<?php

/**
 * A sign-in from a registered device belongs to it (access_sessions.user_device_id),
 * and every change of that sign-in names the device (app.device_id; design 11,
 * X-Device-Id).
 */

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

const ATTRIBUTION_PASSWORD = 'correct horse battery staple';

beforeEach(function () {
    Carbon::setTestNow('2026-11-28 10:00:00');

    Route::middleware('web')->group(function () {
        Route::get('/_test/device-context', fn () => [
            'device_id' => (string) DB::scalar("select current_setting('app.device_id', true)"),
        ]);
        Route::post('/_test/sign-out-here', function () {
            Auth::guard('web')->logout();

            return ['device_id' => (string) DB::scalar("select current_setting('app.device_id', true)")];
        });
    });
});

/**
 * A user with the test password and a registered phone (status given), then
 * the runtime role.
 *
 * @return array{User, int, string}
 */
function userWithPhone(string $status = 'active'): array
{
    $user = User::factory()->create(['email' => 'rahim@example.com', 'password' => ATTRIBUTION_PASSWORD]);
    $uuid = (string) Str::uuid();
    $deviceId = (int) DB::table('user_devices')->insertGetId([
        'user_id' => $user->id, 'device_uuid' => $uuid, 'client_type' => 'pwa', 'platform' => 'android', 'status' => $status,
    ]);
    useAppRole();

    return [$user, $deviceId, $uuid];
}

function signInNamingDevice(?string $uuid): void
{
    test()->withServerVariables(['REMOTE_ADDR' => '103.4.145.2'])
        ->withHeaders($uuid === null ? [] : ['X-Device-Id' => $uuid])
        ->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => ATTRIBUTION_PASSWORD])
        ->assertOk();
}

/**
 * A new request starts with a fresh context in production; the test keeps one
 * application and one database transaction.
 */
function freshDeviceRequest(): void
{
    app()->forgetScopedInstances();
    setDatabaseContext(['user_id' => '', 'session_id' => '', 'device_id' => '']);
}

/**
 * @return object{user_device_id: int|null}
 */
function lastSessionOf(User $user): object
{
    DB::statement('reset role');

    return DB::table('access_sessions')->where('user_id', $user->id)->orderByDesc('id')->first();
}

describe('signing in from a registered device', function () {
    it('ties the session to the device', function () {
        // Arrange
        [$user, $deviceId, $uuid] = userWithPhone();

        // Act
        signInNamingDevice($uuid);

        // Assert
        expect(lastSessionOf($user)->user_device_id)->toBe($deviceId);
    });

    it('marks the device as seen from the address', function () {
        // Arrange
        [, $deviceId, $uuid] = userWithPhone();

        // Act
        signInNamingDevice($uuid);

        // Assert
        DB::statement('reset role');
        $device = DB::table('user_devices')->where('id', $deviceId)->first();
        expect($device->last_ip)->toBe('103.4.145.2')
            ->and($device->last_seen_at)->not->toBeNull();
    });

    it('runs the later requests on the device', function () {
        // Arrange
        [, $deviceId, $uuid] = userWithPhone();
        signInNamingDevice($uuid);
        freshDeviceRequest();

        // Act
        $context = $this->getJson('/_test/device-context')->json();

        // Assert
        expect($context['device_id'])->toBe((string) $deviceId);
    });

    it('keeps the device once the session has been marked as seen', function () {
        // Arrange
        [, $deviceId, $uuid] = userWithPhone();
        signInNamingDevice($uuid);
        $this->travel(61)->seconds();
        freshDeviceRequest();
        $this->getJson('/_test/device-context');
        freshDeviceRequest();

        // Act
        $context = $this->getJson('/_test/device-context')->json();

        // Assert
        expect($context['device_id'])->toBe((string) $deviceId);
    });

    it('ignores a revoked device', function () {
        // Arrange
        [$user, , $uuid] = userWithPhone('revoked');

        // Act
        signInNamingDevice($uuid);

        // Assert
        expect(lastSessionOf($user)->user_device_id)->toBeNull();
    });

    it('ignores a device the user never registered', function () {
        // Arrange
        [$user] = userWithPhone();

        // Act
        signInNamingDevice((string) Str::uuid());

        // Assert
        expect(lastSessionOf($user)->user_device_id)->toBeNull();
    });

    it('ignores a device id that is not a UUID', function () {
        // Arrange
        [$user] = userWithPhone();

        // Act
        signInNamingDevice('my-phone');

        // Assert
        expect(lastSessionOf($user)->user_device_id)->toBeNull();
    });
});

describe('registering the device after signing in', function () {
    it('ties the current session to it', function () {
        // Arrange
        [$user] = userWithPhone();
        signInNamingDevice(null);
        $uuid = (string) Str::uuid();

        // Act
        $this->putJson("/api/v1/devices/{$uuid}", ['client_type' => 'pwa', 'platform' => 'android'])->assertCreated();

        // Assert
        DB::statement('reset role');
        $deviceId = DB::table('user_devices')->where('device_uuid', $uuid)->value('id');
        expect(lastSessionOf($user)->user_device_id)->toBe($deviceId);
    });

    it('runs the later requests on it', function () {
        // Arrange
        userWithPhone();
        signInNamingDevice(null);
        $uuid = (string) Str::uuid();
        $this->putJson("/api/v1/devices/{$uuid}", ['client_type' => 'pwa', 'platform' => 'android']);
        freshDeviceRequest();

        // Act
        $context = $this->getJson('/_test/device-context')->json();

        // Assert
        DB::statement('reset role');
        expect($context['device_id'])->toBe((string) DB::table('user_devices')->where('device_uuid', $uuid)->value('id'));
    });

    it('leaves a session that already has a device alone', function () {
        // Arrange
        [$user, $deviceId, $uuid] = userWithPhone();
        signInNamingDevice($uuid);
        $other = (string) Str::uuid();

        // Act
        $this->putJson("/api/v1/devices/{$other}", ['client_type' => 'browser', 'platform' => 'web'])->assertCreated();

        // Assert
        expect(lastSessionOf($user)->user_device_id)->toBe($deviceId);
    });

    it('keeps the later requests on the device of the sign-in', function () {
        // Arrange
        [, $deviceId, $uuid] = userWithPhone();
        signInNamingDevice($uuid);
        $other = (string) Str::uuid();
        $this->putJson("/api/v1/devices/{$other}", ['client_type' => 'browser', 'platform' => 'web']);
        freshDeviceRequest();

        // Act
        $context = $this->getJson('/_test/device-context')->json();

        // Assert
        expect($context['device_id'])->toBe((string) $deviceId);
    });
});

describe('signing out', function () {
    it('leaves later requests without a device', function () {
        // Arrange
        [, , $uuid] = userWithPhone();
        signInNamingDevice($uuid);
        $this->postJson('/api/v1/auth/logout');
        freshDeviceRequest();

        // Act
        $context = $this->getJson('/_test/device-context')->json();

        // Assert
        expect($context['device_id'])->toBe('');
    });

    it('leaves the rest of that request without a device', function () {
        // Arrange
        [, , $uuid] = userWithPhone();
        signInNamingDevice($uuid);

        // Act
        $context = $this->postJson('/_test/sign-out-here')->json();

        // Assert
        expect($context['device_id'])->toBe('');
    });
});
