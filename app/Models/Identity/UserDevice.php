<?php

namespace App\Models\Identity;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use App\Services\Notifications\PushSubscription;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A browser, installed app (PWA) or Flutter app a user signs in from (design
 * 11, device registry). The app picks a UUID once per install and sends it as
 * X-Device-Id. Visible only to its own user (row-level security).
 *
 * @property int $id
 * @property int $user_id
 * @property string $device_uuid
 * @property string $client_type browser / pwa / flutter
 * @property string $platform web / android / ios / desktop
 * @property string $device_kind desktop / mobile / tablet / unknown
 * @property string|null $os_name
 * @property string|null $browser_name
 * @property string|null $device_name
 * @property string|null $app_version
 * @property string|null $locale
 * @property string|null $push_provider webpush / fcm / apns; empty while it gets no messages
 * @property string|null $last_ip
 * @property Carbon|null $last_seen_at
 * @property string $status active / inactive / revoked (status_definitions)
 * @property Carbon|null $created_at
 */
#[Fillable([
    'user_id', 'device_uuid', 'client_type', 'platform', 'device_kind', 'os_name', 'browser_name',
    'device_name', 'app_version', 'locale', 'last_ip', 'last_seen_at',
])]
#[Hidden(['push_token_encrypted'])]
class UserDevice extends Model
{
    use HasLifecycle, SoftDeletes;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Where its push messages go; null without one, or when it was encrypted
     * with another application key.
     */
    public function pushSubscription(): ?PushSubscription
    {
        try {
            $token = $this->getAttribute('push_token_encrypted');
        } catch (DecryptException) {
            return null;
        }

        return is_string($token) ? PushSubscription::fromToken($token) : null;
    }

    public function subscribeToPush(?PushSubscription $subscription): void
    {
        $this->forceFill([
            'push_provider' => $subscription === null ? null : 'webpush',
            'push_token_encrypted' => $subscription?->toToken(),
        ])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'push_token_encrypted' => 'encrypted',
        ];
    }
}
