<?php

namespace App\Http\Resources\Notifications;

use App\Models\Notifications\CustomerMessage;
use App\Services\Notifications\LoggedSms;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A message to a customer. Where it went is masked: a vendor may not read
 * the contacts of the building owner's customers.
 *
 * @mixin CustomerMessage
 */
class CustomerMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event_code,
            'channel' => $this->channel,
            'recipient' => $this->channel === 'sms' ? Str::mask($this->recipient, '*', 3, 5) : Str::mask($this->recipient, '*', 1, max(1, (int) strpos($this->recipient, '@') - 1)),
            'customer' => $this->invoice->customer_name_snapshot ?? $this->payment?->customer_name,
            'invoice' => $this->invoice === null ? null : ['id' => $this->invoice->public_id, 'invoice_no' => $this->invoice->invoice_no],
            'payment' => $this->payment === null ? null : ['id' => $this->payment->public_id, 'payment_no' => $this->payment->payment_no],
            'subject' => $this->subject,
            'message' => $this->message,
            'status' => $this->status,
            // Written to the log, as there is no SMS account yet: nobody got it.
            'only_logged' => $this->provider_reference === LoggedSms::REFERENCE,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
