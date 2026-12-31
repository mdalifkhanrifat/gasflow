<?php

namespace App\Actions\Identity;

use App\Models\Identity\AccessSession;
use App\Models\Identity\UserDevice;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Profile page signs the user out elsewhere: one of their other open
 * sessions, or a device (revoked for good, with its open sessions); a new
 * password signs out every other session (D71-1). The
 * remember-me token is renewed too, so no remember cookie brings a revoked
 * session back; the next request of a revoked session is signed out
 * (TrackAccessSession). Only the user's own rows (the database refuses any
 * other); the current session is left with sign-out.
 */
final class RevokeAccess
{
    /**
     * @throws ModelNotFoundException for another user's or an ended session
     * @throws ValidationException for the current session
     */
    public function session(User $user, int $sessionId, ?int $currentSessionId): void
    {
        if ($sessionId === $currentSessionId) {
            throw ValidationException::withMessages(['session' => __('auth.sign_out_current')]);
        }

        $session = AccessSession::query()
            ->whereKey($sessionId)
            ->where('user_id', $user->id)
            ->whereNull('ended_at')
            ->first() ?? throw (new ModelNotFoundException)->setModel(AccessSession::class);

        $this->end([$session->id], $user);
    }

    /**
     * @throws ModelNotFoundException for another user's or a revoked device
     * @throws ValidationException for the device of the current session
     */
    public function device(User $user, string $deviceUuid, ?int $currentDeviceId): void
    {
        $device = UserDevice::query()
            ->where('device_uuid', $deviceUuid)
            ->where('user_id', $user->id)
            ->where('status', '!=', 'revoked')
            ->first() ?? throw (new ModelNotFoundException)->setModel(UserDevice::class);

        if ($device->id === $currentDeviceId) {
            throw ValidationException::withMessages(['device' => __('auth.sign_out_current')]);
        }

        $device->forceFill(['status' => 'revoked'])->save();
        $this->end(AccessSession::query()
            ->where('user_id', $user->id)
            ->where('user_device_id', $device->id)
            ->whereNull('ended_at')
            ->pluck('id')
            ->all(), $user);
    }

    /**
     * After a new password every open session of the user ends but the kept
     * one: the current session after a change, none after a reset by email.
     */
    public function otherSessions(User $user, ?int $keptSessionId): void
    {
        $this->end(AccessSession::query()
            ->where('user_id', $user->id)
            ->whereNull('ended_at')
            ->when($keptSessionId !== null, fn ($query) => $query->whereKeyNot($keptSessionId))
            ->pluck('id')
            ->all(), $user);
    }

    /**
     * @param  array<int, mixed>  $sessionIds
     */
    private function end(array $sessionIds, User $user): void
    {
        AccessSession::query()
            ->whereKey($sessionIds)
            ->update(['status' => 'revoked', 'ended_at' => Date::now(), 'end_reason' => 'revoked']);
        // Signed out there: no push messages either, unless another session is still open on the device.
        UserDevice::query()
            ->where('user_id', $user->id)
            ->whereNotNull('push_provider')
            ->whereIn('id', AccessSession::query()->whereKey($sessionIds)->select('user_device_id'))
            ->whereNotIn('id', AccessSession::query()->where('user_id', $user->id)->whereNull('ended_at')->whereNotNull('user_device_id')->select('user_device_id'))
            ->get()
            ->each(fn (UserDevice $device) => $device->subscribeToPush(null));
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }
}
