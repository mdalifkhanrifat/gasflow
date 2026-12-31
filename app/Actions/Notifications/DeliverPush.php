<?php

namespace App\Actions\Notifications;

use App\Enums\Notifications\PushEvent;
use App\Enums\Notifications\PushOutcome;
use App\Models\Buildings\Building;
use App\Models\Identity\UserDevice;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Notifications\UserNotification;
use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Notifications\PushGateway;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Sends a user one message on every phone they switched it on for, and
 * keeps it in notifications. Works as that user (row-level security, V7.59),
 * whoever caused the message, and asks their permission again: they may have
 * lost it since. Nothing is kept while the push services are asked, so no
 * transaction waits for them.
 */
final class DeliverPush
{
    /** Statuses after which a message is not sent again. */
    private const array DONE = ['sent', 'delivered', 'cancelled'];

    public function __construct(
        private readonly DatabaseContext $context,
        private readonly PushGateway $gateway,
    ) {}

    /**
     * @param  string  $about  what it is about: the user hears of it once
     * @param  array<string, string>  $days  dates for the text, by placeholder
     * @return bool false when no phone was reached and trying later may help
     */
    public function handle(int $userId, int $organizationId, int $buildingId, PushEvent $event, string $about, array $days): bool
    {
        if (! $this->gateway->isOn()) {
            return true;
        }
        $recipient = ['user_id' => $userId, 'organization_id' => $organizationId];

        $devices = $this->context->temporarily($recipient, fn (): Collection => $this->devices($userId, $buildingId, $event));
        if ($devices->isEmpty()) {
            return true;
        }
        $notification = $this->context->temporarily($recipient, fn (): ?UserNotification => $this->notification($userId, $organizationId, $buildingId, $event, $about, $days));
        if ($notification === null) {
            return true;
        }

        $payload = json_encode([
            'title' => $notification->subject, 'body' => $notification->message, 'url' => $event->page(), 'tag' => "{$event->value}:{$about}",
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $outcomes = $devices->map(function (UserDevice $device) use ($payload, $event, $about): PushOutcome {
            $subscription = $device->pushSubscription();

            return $subscription === null ? PushOutcome::Gone : $this->gateway->send($subscription, $payload, "{$event->value}:{$about}");
        });
        $this->context->temporarily($recipient, fn () => $this->record($notification, $devices, $outcomes));

        return $outcomes->contains(PushOutcome::Accepted) || ! $outcomes->contains(PushOutcome::Later);
    }

    /**
     * The phones that get it; none once the user may no longer act on it.
     *
     * @return Collection<int, UserDevice>
     */
    private function devices(int $userId, int $buildingId, PushEvent $event): Collection
    {
        return DB::scalar('select app_current_user_has_permission(?, ?)', [$event->permission(), $buildingId])
            ? UserDevice::query()->active()->where('user_id', $userId)->where('push_provider', 'webpush')->orderBy('id')->get()->toBase()
            : new Collection;
    }

    /**
     * The message, now being sent; null when it was sent before.
     *
     * @param  array<string, string>  $days
     */
    private function notification(int $userId, int $organizationId, int $buildingId, PushEvent $event, string $about, array $days): ?UserNotification
    {
        $locale = User::query()->findOrFail($userId)->preferredLocale() ?? Organization::query()->findOrFail($organizationId)->default_locale;
        $template = NotificationTemplate::forPush($event, $locale, $organizationId);
        $notification = UserNotification::query()->createOrFirst(
            ['user_id' => $userId, 'channel' => 'push', 'event_code' => $event->value, 'dedupe_key' => $about],
            [
                'building_id' => $buildingId, 'notification_template_id' => $template->id, 'locale' => $locale,
                ...$template->render([
                    'building' => Building::query()->findOrFail($buildingId)->name,
                    ...array_map(fn (string $day): string => $this->day($day, $locale), $days),
                ]),
            ],
        )->refresh();

        if (in_array($notification->status, self::DONE, true)) {
            return null;
        }
        // One left at sending was cut off: it may go again, the phone shows it once (its tag).
        if ($notification->status === 'failed') {
            $notification->transitionTo('queued');
        }

        return $notification->status === 'sending' ? $notification : $notification->transitionTo('sending');
    }

    /**
     * @param  Collection<int, UserDevice>  $devices
     * @param  Collection<int, PushOutcome>  $outcomes  by the same keys
     */
    private function record(UserNotification $notification, Collection $devices, Collection $outcomes): void
    {
        foreach ($devices as $key => $device) {
            // Unless the phone subscribed anew meanwhile.
            if ($outcomes[$key] === PushOutcome::Gone && $device->fresh()?->pushSubscription()?->endpoint === $device->pushSubscription()?->endpoint) {
                $device->subscribeToPush(null);
            }
        }

        $notification->forceFill($outcomes->contains(PushOutcome::Accepted)
            ? ['status' => 'sent', 'sent_at' => Date::now(), 'error_message' => null]
            : ['status' => 'failed', 'error_message' => 'No phone took it: '.$outcomes->map(fn (PushOutcome $outcome): string => $outcome->value)->join(', ')],
        )->save();
    }

    /** A day in the recipient's language and digits, without the year. */
    private function day(string $day, string $locale): string
    {
        // Not IntlDateFormatter: the image has no Bangla data for it.
        return Date::parse($day)->settings(['locale' => $locale])->isoFormat('OD MMMM');
    }
}
