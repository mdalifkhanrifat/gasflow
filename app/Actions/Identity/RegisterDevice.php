<?php

namespace App\Actions\Identity;

use App\Models\Identity\AccessSession;
use App\Models\Identity\UserDevice;
use App\Models\User;
use App\Services\RequestContext\Device;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * Registers the device a user works from, or refreshes it when the app sends
 * the same UUID again (one row per user and device, design 11). The device
 * kind, OS and browser come from the user agent, never from the app. A
 * revoked device stays revoked: the app has to start over with a new UUID.
 *
 * An app registers right after its first sign-in, so the access session of
 * that sign-in, not yet tied to a device, now belongs to this one.
 */
final class RegisterDevice
{
    /**
     * @param  array{client_type: string, platform: string, device_name?: string|null, app_version?: string|null, locale?: string|null}  $details
     */
    public function handle(User $user, string $deviceUuid, array $details, ?Device $device, ?string $ip, ?int $accessSessionId = null): UserDevice
    {
        $existing = UserDevice::query()->where('user_id', $user->id)->where('device_uuid', $deviceUuid)->first();

        if ($existing?->status === 'revoked') {
            throw ValidationException::withMessages(['device_uuid' => __('This device was revoked.')]);
        }

        $userDevice = $existing ?? new UserDevice(['user_id' => $user->id, 'device_uuid' => $deviceUuid]);

        $userDevice->fill([
            'client_type' => $details['client_type'],
            'platform' => $details['platform'],
            'device_name' => $details['device_name'] ?? null,
            'app_version' => $details['app_version'] ?? null,
            'locale' => $details['locale'] ?? null,
            'device_kind' => $device->kind ?? Device::UNKNOWN,
            'os_name' => $device?->os,
            'browser_name' => $device?->browser,
            'last_ip' => $ip,
            'last_seen_at' => Date::now(),
        ])->save();

        if ($accessSessionId !== null) {
            AccessSession::query()
                ->whereKey($accessSessionId)
                ->where('user_id', $user->id)
                ->whereNull('user_device_id')
                ->update(['user_device_id' => $userDevice->id]);
        }

        return $userDevice;
    }
}
