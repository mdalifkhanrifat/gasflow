<?php

namespace App\Models\Identity;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One sign-in: the device, client and place it came from (design 08 §9). Every
 * change made during it points here (created_session_id / updated_session_id),
 * so a record shows who changed it, from which device and where. A log record:
 * never deleted, ended by sign-out, expiry or revocation.
 *
 * Visible to its own user, and to the organization it was used in (V7.28).
 *
 * @property int $id
 * @property string $session_uuid
 * @property int $user_id
 * @property int|null $organization_id
 * @property int|null $user_device_id
 * @property string $client_type browser / pwa / flutter / api / console / maintenance
 * @property string $device_kind desktop / mobile / tablet / server / unknown
 * @property string|null $os_name
 * @property string|null $browser_name
 * @property string $login_method password / otp / magic_link / token / sso / maintenance
 * @property string|null $mfa_method second factor passed: totp / recovery_code (written once)
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $ip_country
 * @property string|null $ip_city
 * @property string $geo_source gps / network / ip / none
 * @property Carbon $started_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason logout / expired / revoked / replaced
 * @property string $status active / ended / expired / revoked (status_definitions)
 */
#[Fillable([
    'user_id', 'organization_id', 'user_device_id', 'client_type', 'device_kind', 'os_name', 'browser_name',
    'app_version', 'login_method', 'mfa_method', 'ip_address', 'user_agent', 'ip_country', 'ip_city',
    'geo_lat', 'geo_lon', 'geo_accuracy_m', 'geo_source', 'geo_captured_at', 'started_at', 'last_seen_at',
])]
class AccessSession extends Model
{
    use HasLifecycle;

    /** Seen within this many minutes: online now (as v_active_users_now). */
    public const int ONLINE_MINUTES = 15;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'ended_at' => 'datetime',
            'geo_captured_at' => 'datetime',
        ];
    }
}
