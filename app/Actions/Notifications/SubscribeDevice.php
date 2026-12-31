<?php

namespace App\Actions\Notifications;

use App\Models\Identity\UserDevice;
use App\Models\User;
use App\Services\Notifications\PushGateway;
use App\Services\Notifications\PushSubscription;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Switches push messages on and off for a device of the user. They go on
 * after the session timed out, until the user signs out there, switches
 * them off or revokes the device (owner, 2026-12-31).
 */
final class SubscribeDevice
{
    public function __construct(private readonly PushGateway $gateway) {}

    /**
     * @throws ModelNotFoundException for a device not registered, revoked or another user's
     * @throws ValidationException while push is off
     */
    public function on(User $user, string $deviceUuid, PushSubscription $subscription): UserDevice
    {
        if (! $this->gateway->isOn()) {
            throw ValidationException::withMessages(['endpoint' => __('notifications.push_off')]);
        }

        return DB::transaction(function () use ($user, $deviceUuid, $subscription): UserDevice {
            $device = $this->device($user, $deviceUuid);
            // A browser that registered again has one subscription: it would get every message twice.
            UserDevice::query()->where('user_id', $user->id)->whereKeyNot($device->id)->whereNotNull('push_provider')->get()
                ->filter(fn (UserDevice $other): bool => $other->pushSubscription()?->endpoint === $subscription->endpoint)
                ->each(fn (UserDevice $other) => $other->subscribeToPush(null));
            $device->subscribeToPush($subscription);

            return $device;
        });
    }

    /**
     * @throws ModelNotFoundException for a device not registered, revoked or another user's
     */
    public function off(User $user, string $deviceUuid): void
    {
        $this->device($user, $deviceUuid)->subscribeToPush(null);
    }

    private function device(User $user, string $deviceUuid): UserDevice
    {
        return UserDevice::query()
            ->where('user_id', $user->id)
            ->where('device_uuid', $deviceUuid)
            ->where('status', 'active')
            ->firstOrFail();
    }
}
