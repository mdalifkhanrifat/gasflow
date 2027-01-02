<?php

namespace App\Actions\Notifications;

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Jobs\Notifications\SendCustomerMessage;
use App\Models\Organizations\Organization;
use App\Models\Payments\Payment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Tells customers about their bills and payments once the change is
 * committed, by the channels their gas vendor switched on.
 */
final class TellCustomers
{
    /**
     * @param  iterable<int>  $invoiceIds
     */
    public function billsIssued(Organization $vendor, iterable $invoiceIds): void
    {
        $this->tell($vendor, CustomerEvent::BillIssued, $invoiceIds);
    }

    public function paymentReceived(Organization $vendor, Payment $payment): void
    {
        $this->tell($vendor, CustomerEvent::PaymentReceived, [$payment->id]);
    }

    /**
     * Reminds of the bills due soon or overdue, in every organization that
     * switched it on.
     *
     * @return int how many messages are on their way
     */
    public function billsUnpaid(): int
    {
        /** @var list<object{invoice_id: int, organization_id: int, event: string, channel: string}> $due */
        $due = DB::select('select invoice_id, organization_id, event, channel from customer_reminders_due()');
        foreach ($due as $message) {
            Bus::dispatch(new SendCustomerMessage(CustomerEvent::from($message->event), MessageChannel::from($message->channel), $message->invoice_id, $message->organization_id, null));
        }

        return count($due);
    }

    /**
     * @param  iterable<int>  $recordIds
     */
    private function tell(Organization $vendor, CustomerEvent $event, iterable $recordIds): void
    {
        $channels = array_filter(MessageChannel::cases(), fn (MessageChannel $channel): bool => in_array($event->by($channel), $vendor->customer_messages, true));
        $jobs = [];
        foreach ($recordIds as $recordId) {
            foreach ($channels as $channel) {
                $jobs[] = new SendCustomerMessage($event, $channel, $recordId, $vendor->id, (int) Auth::id());
            }
        }

        // The work is saved by then: a queue that is down must not make it look failed.
        DB::afterCommit(fn () => rescue(fn () => array_map(Bus::dispatch(...), $jobs)));
    }
}
