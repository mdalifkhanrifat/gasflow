<?php

namespace App\Services\Notifications;

use App\Enums\Notifications\CustomerEvent;

/**
 * Made-up values for the placeholders of an event, to show what a text looks
 * like to a customer. Its keys are the placeholders a text may use; the real
 * values are in DeliverCustomerMessage.
 */
final class SampleMessage
{
    /** @return array<string, string> by placeholder */
    public static function values(CustomerEvent $event, string $locale, string $vendor): array
    {
        $customer = ['vendor' => $vendor, 'customer' => $locale === 'bn' ? 'রহিমা বেগম' : 'Rahima Begum'];

        return match ($event) {
            CustomerEvent::BillIssued, CustomerEvent::BillDueSoon, CustomerEvent::BillOverdue => [
                ...$customer,
                'month' => LocalText::month('2026-12-31', $locale),
                'due' => LocalText::amount('1250.00', $locale),
                'due_day' => LocalText::day('2027-01-15', $locale),
                'total' => LocalText::amount('1400.00', $locale),
                'invoice' => 'GAS/B-01/202612/0007',
            ],
            CustomerEvent::PaymentReceived => [
                ...$customer,
                'amount' => LocalText::amount('1250.00', $locale),
                'day' => LocalText::day('2027-01-10', $locale),
                'receipt' => 'B-01/R2027/0007',
            ],
        };
    }
}
