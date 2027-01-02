<?php

namespace App\Enums\Notifications;

use App\Models\Billing\Invoice;

/**
 * What a customer is told about (owner, 2027-01-02). The value is the
 * event_code of its templates (migrations 000187 and 000189).
 */
enum CustomerEvent: string
{
    case BillIssued = 'invoice.issued';
    case BillDueSoon = 'invoice.due_soon';
    case BillOverdue = 'invoice.overdue';
    case PaymentReceived = 'payment.received';

    /** Whether it is about an invoice, not a payment. */
    public function aboutBill(): bool
    {
        return $this !== self::PaymentReceived;
    }

    /**
     * Whether a bill is still in the state the event tells of: a reminder
     * may wait in the queue while its customer pays.
     */
    public function appliesTo(Invoice $invoice): bool
    {
        return match ($this) {
            self::BillIssued => ! in_array($invoice->status, ['draft', 'approved', 'void', 'written_off'], true),
            self::BillDueSoon => in_array($invoice->shownStatus(), ['issued', 'partially_paid'], true),
            self::BillOverdue => $invoice->shownStatus() === 'overdue',
            self::PaymentReceived => false,
        };
    }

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
