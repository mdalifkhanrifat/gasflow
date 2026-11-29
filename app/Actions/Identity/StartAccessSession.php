<?php

namespace App\Actions\Identity;

use App\Models\Identity\AccessSession;
use App\Models\Identity\UserDevice;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\RequestContext\Device;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * Records a sign-in in access_sessions with the device and user agent it came
 * from, and the client, IP place and consented GPS fix the request context
 * holds (the RequestContext middleware filled it). When the app names one of
 * the user's registered devices (X-Device-Id) that is not revoked, the
 * session belongs to it and the device is marked as seen.
 *
 * Written as the signing-in user: row-level security keeps a session to its
 * own user (V7.28), and nobody is signed in yet when Laravel fires its Login
 * event.
 */
final class StartAccessSession
{
    public function __construct(private readonly DatabaseContext $context) {}

    public function handle(User $user, string $loginMethod, ?Device $device, ?string $userAgent, ?string $deviceUuid = null, ?string $mfaMethod = null): AccessSession
    {
        $place = array_map(fn (string $value) => $value === '' ? null : $value, $this->context->values());
        $gps = ($place['geo_source'] ?? null) === 'gps';
        $now = Date::now();

        return $this->context->temporarily(['user_id' => $user->id], fn () => AccessSession::create([
            'user_id' => $user->id,
            'user_device_id' => $deviceUuid === null ? null : $this->seenDevice($user, $deviceUuid, $place['ip'] ?? null, $now),
            'client_type' => $place['client_type'] ?? 'browser',
            'device_kind' => $place['device_kind'] ?? Device::UNKNOWN,
            'os_name' => $device?->os,
            'browser_name' => $device?->browser,
            'login_method' => $loginMethod,
            'mfa_method' => $mfaMethod,
            'ip_address' => $place['ip'] ?? null,
            'user_agent' => $userAgent === null ? null : Str::limit($userAgent, 500, ''),
            'ip_country' => $place['ip_country'] ?? null,
            'ip_city' => $place['ip_city'] ?? null,
            'geo_lat' => $place['geo_lat'] ?? null,
            'geo_lon' => $place['geo_lon'] ?? null,
            'geo_accuracy_m' => $place['geo_accuracy_m'] ?? null,
            'geo_source' => $place['geo_source'] ?? 'none',
            'geo_captured_at' => $gps ? $now : null,
            'started_at' => $now,
            'last_seen_at' => $now,
        ]));
    }

    /**
     * The id of the user's registered device with this UUID, marked as seen now.
     */
    private function seenDevice(User $user, string $deviceUuid, ?string $ip, CarbonInterface $now): ?int
    {
        $userDevice = UserDevice::query()
            ->where('user_id', $user->id)
            ->where('device_uuid', $deviceUuid)
            ->whereNot('status', 'revoked')
            ->first();

        $userDevice?->update(['last_seen_at' => $now, 'last_ip' => $ip]);

        return $userDevice?->id;
    }
}
