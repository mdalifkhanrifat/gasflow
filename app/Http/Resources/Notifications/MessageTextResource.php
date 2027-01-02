<?php

namespace App\Http\Resources\Notifications;

use App\Enums\Notifications\CustomerEvent;
use App\Models\Notifications\NotificationTemplate;
use App\Services\Notifications\SampleMessage;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The text in use of a message to customers, with the placeholders it may
 * use and a sample of each, in its language.
 *
 * @mixin NotificationTemplate
 */
class MessageTextResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'event' => $this->event_code,
            'channel' => $this->channel,
            'locale' => $this->locale,
            'subject' => $this->subject,
            'body' => $this->body,
            // The organization's, not the platform's.
            'own' => $this->organization_id !== null,
            'samples' => SampleMessage::values(CustomerEvent::from($this->event_code), $this->locale, app(TenantContext::class)->organization()->name ?? ''),
        ];
    }
}
