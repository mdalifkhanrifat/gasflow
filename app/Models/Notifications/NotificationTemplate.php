<?php

namespace App\Models\Notifications;

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Enums\Notifications\PushEvent;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The text of a notification per event, channel and language, with
 * placeholders in braces. The app writes only an organization's own texts to customers
 * (WordCustomerMessage, V7.80).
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

    /**
     * The ones in use for messages to the customers of an organization.
     *
     * @return Collection<int, self>
     */
    public static function toCustomers(int $organizationId): Collection
    {
        return self::ownFirst($organizationId)
            ->whereIn('event_code', array_column(CustomerEvent::cases(), 'value'))
            ->whereIn('channel', array_column(MessageChannel::cases(), 'value'))
            ->get()
            ->unique(fn (self $template): string => "{$template->event_code}:{$template->channel}:{$template->locale}")
            ->sortBy([['event_code', 'asc'], ['channel', 'desc'], ['locale', 'asc']])
            ->values();
    }

    private static function inUse(string $event, string $channel, string $locale, int $organizationId): self
    {
        return self::ownFirst($organizationId)
            ->where(['event_code' => $event, 'channel' => $channel, 'locale' => $locale])
            ->firstOrFail();
    }

    /** @return Builder<self> the organization's before the platform's, the newest version first */
    private static function ownFirst(int $organizationId): Builder
    {
        return self::query()->active()
            ->where(fn ($query) => $query->whereNull('organization_id')->orWhere('organization_id', $organizationId))
            ->orderByRaw('organization_id is null')
            ->orderByDesc('version_no');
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

        // A long name must not make the subject longer than its column.
        return ['subject' => mb_substr(strtr((string) $this->subject, $pairs), 0, 180), 'message' => strtr($this->body, $pairs)];
    }
}
