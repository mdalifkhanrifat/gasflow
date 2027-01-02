<?php

namespace App\Actions\Notifications;

use App\Actions\Portal\ManageGuestLinks;
use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Notifications\CustomerMessage;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Organizations\Organization;
use App\Models\Payments\Payment;
use App\Models\Portal\GuestLink;
use App\Notifications\Customers\CustomerEmail;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Notifications\LocalText;
use App\Services\Notifications\LoggedSms;
use App\Services\Notifications\SmsSender;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends a customer one message about a bill or a payment and keeps it in
 * notifications. Works as who issued or recorded it, a reminder as nobody,
 * in the organization that collects it. No transaction waits for the provider. The email about an
 * issued bill carries a link to it where the plan has links; the link's
 * token is kept nowhere, so each try makes a new one. A reminder has none: a
 * new link would end the one the customer has.
 */
final class DeliverCustomerMessage
{
    public function __construct(
        private readonly DatabaseContext $context,
        private readonly SmsSender $sms,
        private readonly ManageGuestLinks $links,
    ) {}

    /**
     * @throws Throwable when it was not sent and trying later may help
     */
    public function handle(CustomerEvent $event, MessageChannel $channel, int $recordId, int $organizationId, ?int $actorId): void
    {
        $as = ['user_id' => $actorId, 'organization_id' => $organizationId];
        $prepared = $this->context->temporarily($as, fn (): ?array => $this->prepare($event, $channel, $recordId, $organizationId));
        if ($prepared === null) {
            return;
        }
        [$message, $vendor, $billUrl] = $prepared;

        try {
            $reference = match ($channel) {
                MessageChannel::Sms => $this->sms->send($message->recipient, $message->message),
                MessageChannel::Email => $this->email($message, $vendor, $billUrl),
            };
        } catch (Throwable $exception) {
            $this->context->temporarily($as, fn () => $message->forceFill(['status' => 'failed', 'error_message' => mb_substr($exception->getMessage(), 0, 500)])->save());

            throw $exception;
        }
        // Written to the log only, it reached nobody: it does not count as sent.
        $went = $reference === LoggedSms::REFERENCE ? ['status' => 'cancelled'] : ['status' => 'sent', 'sent_at' => Date::now()];
        $this->context->temporarily($as, fn () => $message->forceFill([...$went, 'provider_reference' => $reference, 'error_message' => null])->save());
    }

    /**
     * @return array{CustomerMessage, Organization, string|null}|null null when there is nobody to tell, or it was sent before
     */
    private function prepare(CustomerEvent $event, MessageChannel $channel, int $recordId, int $organizationId): ?array
    {
        $about = $event->aboutBill() ? ['invoice_id' => $recordId, 'payment_id' => null] : ['invoice_id' => null, 'payment_id' => $recordId];
        /** @var object{customer_id: int, phone: string|null, email: string|null, locale: string}|null $contact */
        $contact = DB::selectOne('select customer_id, phone, email, locale from customer_contact(?, ?)', array_values($about));
        $recipient = $channel === MessageChannel::Sms ? $contact?->phone : $contact?->email;
        $record = $event->aboutBill()
            ? Invoice::query()->with('cycle')->whereKey($recordId)->get()->first(fn (Invoice $invoice): bool => $event->appliesTo($invoice))
            : Payment::query()->names()->where('status', 'succeeded')->find($recordId);
        if ($contact === null || $recipient === null || $record === null) {
            return null;
        }

        $vendor = Organization::query()->findOrFail($organizationId);
        $key = [...$about, 'channel' => $channel->value, 'event_code' => $event->value];
        $message = CustomerMessage::query()->where($key)->lockForUpdate()->first();
        if ($message === null) {
            $template = NotificationTemplate::forCustomer($event, $channel, $contact->locale, $organizationId);
            $message = new CustomerMessage;
            $message->forceFill([
                ...$key, 'organization_id' => $organizationId, 'customer_id' => $contact->customer_id, 'recipient' => $recipient,
                'notification_template_id' => $template->id, 'locale' => $contact->locale,
                ...$template->render(['vendor' => $vendor->name, ...$record instanceof Invoice ? $this->bill($record, $contact->locale) : $this->receipt($record, $contact->locale)]),
            ])->save();
            $message->refresh();
        }
        if (! $message->startSending()) {
            return null;
        }

        return [$message, $vendor, $record instanceof Invoice && $event === CustomerEvent::BillIssued && $channel === MessageChannel::Email ? $this->link($record) : null];
    }

    /** @return array<string, string> the placeholders of a bill's messages */
    private function bill(Invoice $invoice, string $locale): array
    {
        return [
            'customer' => $invoice->customer_name_snapshot,
            'invoice' => $invoice->invoice_no,
            'month' => LocalText::month($invoice->cycle->ends_on->toDateString(), $locale),
            'total' => LocalText::amount($invoice->total, $locale),
            'due' => LocalText::amount($invoice->balance()['due'], $locale),
            'due_day' => LocalText::day($this->dayAt($invoice->building_id, $invoice->due_at ?? Date::now()), $locale),
        ];
    }

    /** @return array<string, string> the placeholders of a payment's messages */
    private function receipt(Payment $payment, string $locale): array
    {
        return [
            'customer' => (string) $payment->customer_name,
            'receipt' => $payment->payment_no,
            'amount' => LocalText::amount($payment->amount, $locale),
            'day' => LocalText::day($this->dayAt($payment->building_id, $payment->received_at ?? Date::now()), $locale),
        ];
    }

    private function dayAt(int $buildingId, \DateTimeInterface $moment): string
    {
        return Date::instance($moment)->setTimezone(Building::query()->findOrFail($buildingId)->timezone)->toDateString();
    }

    private function link(Invoice $invoice): ?string
    {
        $may = DB::scalar("select app_current_user_has_permission('billing.manage', ?) and building_has_feature(?, 'portal.guest_magic_link')", [$invoice->building_id, $invoice->building_id]);

        return $may === true ? GuestLink::address($this->links->make($invoice)[1]) : null;
    }

    private function email(CustomerMessage $message, Organization $vendor, ?string $billUrl): null
    {
        Notification::route('mail', $message->recipient)
            ->notifyNow((new CustomerEmail($vendor->name, (string) $message->subject, $message->message, $billUrl))->locale($message->locale));

        return null;
    }
}
