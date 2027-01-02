<?php

namespace App\Actions\Notifications;

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Organizations\Organization;
use Illuminate\Support\Facades\DB;

/**
 * The organization's own text of a message to customers: a new one is the
 * next version and ends the one before; without one the platform's is used.
 * The database checks organization.update too (V7.80).
 */
final class WordCustomerMessage
{
    /**
     * @param  array{subject?: string|null, body: string}  $text
     */
    public function write(Organization $organization, CustomerEvent $event, MessageChannel $channel, string $locale, array $text): void
    {
        DB::transaction(function () use ($organization, $event, $channel, $locale, $text): void {
            $this->useThePlatforms($organization, $event, $channel, $locale);
            $about = ['organization_id' => $organization->id, 'event_code' => $event->value, 'channel' => $channel->value, 'locale' => $locale];
            $template = new NotificationTemplate;
            $template->forceFill([
                ...$about,
                'subject' => $channel === MessageChannel::Email ? $text['subject'] ?? null : null,
                'body' => $text['body'],
                'version_no' => 1 + (int) NotificationTemplate::query()->withTrashed()->where($about)->max('version_no'),
            ])->save();
        });
    }

    public function useThePlatforms(Organization $organization, CustomerEvent $event, MessageChannel $channel, string $locale): void
    {
        DB::transaction(function () use ($organization, $event, $channel, $locale): void {
            // One at a time, so two writers do not make the same version.
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            NotificationTemplate::query()->active()
                ->where(['organization_id' => $organization->id, 'event_code' => $event->value, 'channel' => $channel->value, 'locale' => $locale])
                ->get()->each(fn (NotificationTemplate $own) => $own->deactivate());
        });
    }
}
