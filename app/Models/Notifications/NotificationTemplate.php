<?php

namespace App\Models\Notifications;

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Enums\Notifications\PushEvent;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The text of a notification per event, channel and language, with
 * placeholders in braces. Read-only for the app until Phase 10 (V7.59).
 *
 * @property int $id
 * @property int|null $organization_id empty for the platform's own
 * @property string $event_code
 * @property string $channel in_app / sms / email / push
 * @property string $locale
 * @property string|null $subject
 * @property string $body
 * @property int $version_no
 */
class NotificationTemplate extends Model
{
    use HasLifecycle, SoftDeletes;

    /**
     * The one in use for a push: the organization's own before the
     * platform's, the newest version.
     */
    public static function forPush(PushEvent $event, string $locale, int $organizationId): self
    {
        return self::inUse($event->value, 'push', $locale, $organizationId);
    }

    /**
     * As forPush(), for a message to a customer.
     */
    public static function forCustomer(CustomerEvent $event, MessageChannel $channel, string $locale, int $organizationId): self
    {
        return self::inUse($event->value, $channel->value, $locale, $organizationId);
    }

    private static function inUse(string $event, string $channel, string $locale, int $organizationId): self
    {
        return self::query()->active()
            ->where(['event_code' => $event, 'channel' => $channel, 'locale' => $locale])
            ->where(fn ($query) => $query->whereNull('organization_id')->orWhere('organization_id', $organizationId))
            ->orderByRaw('organization_id is null')
            ->orderByDesc('version_no')
            ->firstOrFail();
    }

    /**
     * @param  array<string, string>  $values  by placeholder
     * @return array{subject: string, message: string}
     */
    public function render(array $values): array
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs['{'.$name.'}'] = $value;
        }

        return ['subject' => strtr((string) $this->subject, $pairs), 'message' => strtr($this->body, $pairs)];
    }
}
