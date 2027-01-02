<?php

namespace App\Enums\Notifications;

/**
 * What a customer is told about (owner, 2027-01-02). The value is the
 * event_code of its templates (migration 000187).
 */
enum CustomerEvent: string
{
    case BillIssued = 'invoice.issued';
    case PaymentReceived = 'payment.received';

    /** The setting that switches it on by a channel (organizations.customer_messages). */
    public function by(MessageChannel $channel): string
    {
        return "{$this->value}:{$channel->value}";
    }

    /** @return list<string> every such setting */
    public static function settings(): array
    {
        $settings = [];
        foreach (self::cases() as $event) {
            foreach (MessageChannel::cases() as $channel) {
                $settings[] = $event->by($channel);
            }
        }

        return $settings;
    }
}
