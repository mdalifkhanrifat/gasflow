<?php

/**
 * The device registry (design 11): the app registers itself with the UUID it
 * sends as X-Device-Id; one row per user and device, visible to that user only.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

const DEVICE_UUID = '0b6f3c2e-6a51-4d6c-9f3e-2b8f1d7c4a10';
const DEVICE_BROWSER = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

/**
 * A signed-in user on the runtime role.
 */
function deviceOwner(): User
{
    $user = User::factory()->create();
    useAppRole();
    test()->actingAs($user);

    return $user;
}

/**
 * @param  array<string, mixed>  $details
 */
function registerDevice(array $details = [], string $uuid = DEVICE_UUID): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '103.4.145.2'])
        ->withHeaders(['User-Agent' => DEVICE_BROWSER])
        ->putJson("/api/v1/devices/{$uuid}", ['client_type' => 'pwa', 'platform' => 'android', ...$details]);
}

/**
 * The devices of a user, read past row-level security.
 *
 * @return list<object>
 */
function devicesOf(User $user): array
{
    DB::statement('reset role');

    return DB::table('user_devices')->where('user_id', $user->id)->orderBy('id')->get()->all();
}

describe('registering a device', function () {
    it('adds the device of the signed-in user, recognised from the user agent', function () {
        // Arrange
        $user = deviceOwner();

        // Act
        $response = registerDevice(['device_name' => 'Rahim phone', 'app_version' => '1.0.0', 'locale' => 'bn']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.id', DEVICE_UUID)->assertJsonPath('data.status', 'active');
        $device = devicesOf($user)[0];
        expect([$device->client_type, $device->platform, $device->device_kind, $device->os_name, $device->browser_name])
            ->toBe(['pwa', 'android', 'mobile', 'Android', 'Chrome Mobile'])
            ->and([$device->device_name, $device->app_version, $device->locale, $device->last_ip])
            ->toBe(['Rahim phone', '1.0.0', 'bn', '103.4.145.2'])
            ->and($device->last_seen_at)->not->toBeNull();
    });

    it('refreshes the same device when the app registers again', function () {
        // Arrange
        $user = deviceOwner();
        registerDevice(['app_version' => '1.0.0']);

        // Act
        $response = registerDevice(['app_version' => '1.1.0']);

        // Assert
        $response->assertOk();
        expect(array_column(devicesOf($user), 'app_version'))->toBe(['1.1.0']);
    });

    it('keeps the devices of different users apart', function () {
        // Arrange
        $second = User::factory()->create();
        $first = deviceOwner();
        registerDevice(['device_name' => 'First phone']);
        $this->actingAs($second);

        // Act
        $response = registerDevice(['device_name' => 'Second phone']);

        // Assert
        $response->assertCreated();
        expect(array_column(devicesOf($first), 'device_name'))->toBe(['First phone'])
            ->and(array_column(devicesOf($second), 'device_name'))->toBe(['Second phone']);
    });

    it('refuses a device the user revoked', function () {
        // Arrange
        $user = deviceOwner();
        registerDevice();
        DB::table('user_devices')->where('user_id', $user->id)->update(['status' => 'revoked']);

        // Act
        $response = registerDevice();

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('device_uuid');
    });

    it('refuses a Flutter app on the web', function () {
        // Arrange
        deviceOwner();

        // Act
        $response = registerDevice(['client_type' => 'flutter', 'platform' => 'web']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('platform');
    });

    it('refuses an id that is not a UUID', function () {
        // Arrange
        deviceOwner();

        // Act
        $response = registerDevice(uuid: 'my-phone');

        // Assert
        $response->assertNotFound();
    });

    it('needs a signed-in user', function () {
        // Arrange
        useAppRole();

        // Act
        $response = registerDevice();

        // Assert
        $response->assertUnauthorized();
    });
});
