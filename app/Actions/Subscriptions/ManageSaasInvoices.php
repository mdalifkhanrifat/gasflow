<?php

namespace App\Actions\Subscriptions;

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\SaasInvoice;
use App\Models\Subscriptions\SaasPayment;
use App\Models\Subscriptions\SubscriptionBuilding;
use App\Services\Lifecycle\StatusRegistry;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The platform's SaaS invoices and their payments
 * (platform.subscription.manage, V7.37). An invoice is issued to a running
 * subscription in its plan's currency, numbered SAAS-<year>-<0001> and fixed
 * from then on; it is voided (with its pending payments failed) or marked
 * overdue by hand. A succeeded payment, or a payment that later succeeds,
 * fails or is refunded, moves the invoice to the status its balance gives
 * (saas_invoice_balance()) in the same transaction. The database holds the
 * same rules; the checks here answer with field errors in the user's
 * language.
 */
final class ManageSaasInvoices
{
    private const string INVOICE = 'saas_invoices';

    private const string PAYMENT = 'saas_payments';

    public function __construct(private readonly StatusRegistry $statuses) {}

    /**
     * @param  numeric-string  $subtotal
     * @param  numeric-string  $taxTotal
     * @param  string|null  $dueOn  a day (Y-m-d), due at its end on the building's calendar
     *
     * @throws ValidationException
     */
    public function issue(BuildingSubscription $subscription, string $subtotal, string $taxTotal, ?string $dueOn): SaasInvoice
    {
        if (! $subscription->is_active) {
            throw ValidationException::withMessages(['subscription_id' => __('subscriptions.invoice_subscription_ended')]);
        }
        $building = SubscriptionBuilding::listing()->whereKey($subscription->building_id)->firstOrFail();
        $now = now()->startOfSecond();

        return DB::transaction(function () use ($subscription, $subtotal, $taxTotal, $dueOn, $building, $now): SaasInvoice {
            $invoice = new SaasInvoice;
            $invoice->forceFill([
                'building_subscription_id' => $subscription->id,
                'invoice_no' => $this->nextNumber($now),
                'currency' => $subscription->planVersion->currency,
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => bcadd($subtotal, $taxTotal, 2),
                'status' => 'issued',
                'issued_at' => $now,
                'due_at' => $dueOn === null ? null : Date::parse($dueOn, $building->timezone)->endOfDay()->startOfSecond()->setTimezone($now->getTimezone()),
            ])->save();

            return $invoice;
        });
    }

    /**
     * Voids an invoice nothing has paid (its pending payments fail with it),
     * or marks it overdue, along the allowed transitions.
     *
     * @throws ValidationException
     */
    public function moveTo(SaasInvoice $invoice, string $status, ?string $reason = null): SaasInvoice
    {
        if (! $this->statuses->canTransition(self::INVOICE, $invoice->status, $status)) {
            throw ValidationException::withMessages(['status' => __('subscriptions.invoice_status_not_allowed')]);
        }
        $balance = $this->balance($invoice);
        if ($status === 'void' && $balance['paid'] !== '0.00') {
            throw ValidationException::withMessages(['status' => __('subscriptions.invoice_void_paid')]);
        }
        if ($status === 'overdue' && $balance['due'] === '0.00') {
            throw ValidationException::withMessages(['status' => __('subscriptions.invoice_status_not_allowed')]);
        }

        return DB::transaction(function () use ($invoice, $status, $reason): SaasInvoice {
            if ($status === 'void') {
                $invoice->payments()->live()->where('status', 'pending')->get()
                    ->each(fn (SaasPayment $payment) => $payment->transitionTo('failed', $reason));
            }

            return $invoice->transitionTo($status, $reason);
        });
    }

    /**
     * Records a payment on an open invoice: pending, or succeeded (at the
     * given time or now), never above what the invoice still owes.
     *
     * @param  numeric-string  $amount
     *
     * @throws ValidationException
     */
    public function pay(SaasInvoice $invoice, string $amount, string $method, string $status, ?string $providerReference, ?CarbonInterface $paidAt): SaasPayment
    {
        $this->requireOpen($invoice);
        $this->requireWithinDue($invoice, $amount);

        return DB::transaction(function () use ($invoice, $amount, $method, $status, $providerReference, $paidAt): SaasPayment {
            $payment = new SaasPayment;
            $payment->forceFill([
                'saas_invoice_id' => $invoice->id,
                'amount' => $amount,
                'currency' => $invoice->currency,
                'method' => $method,
                'provider_reference' => $providerReference,
                'status' => $status,
                'paid_at' => $status === 'succeeded' ? ($paidAt ?? now()->startOfSecond()) : null,
            ])->save();
            $this->settle($invoice);

            return $payment;
        });
    }

    /**
     * Decides a pending payment (succeeded or failed) or refunds a succeeded
     * one, and moves the invoice to the status its balance gives; a refund
     * that reopens a paid invoice needs a reason.
     *
     * @throws ValidationException
     */
    public function movePayment(SaasInvoice $invoice, SaasPayment $payment, string $status, ?string $reason = null): SaasPayment
    {
        if (! $this->statuses->canTransition(self::PAYMENT, $payment->status, $status)) {
            throw ValidationException::withMessages(['status' => __('subscriptions.payment_status_not_allowed')]);
        }
        if ($status === 'succeeded') {
            $this->requireOpen($invoice);
            /** @var numeric-string $amount */
            $amount = $payment->amount;
            $this->requireWithinDue($invoice, $amount);
        }

        return DB::transaction(function () use ($invoice, $payment, $status, $reason): SaasPayment {
            if ($status === 'succeeded') {
                $payment->forceFill(['paid_at' => $payment->paid_at ?? now()->startOfSecond()]);
            }
            $payment->transitionTo($status, $reason);
            $this->settle($invoice, $reason);

            return $payment;
        });
    }

    /**
     * Moves the invoice to the status its succeeded payments give: paid when
     * nothing is due, else overdue stays overdue, else partially paid or
     * issued.
     */
    private function settle(SaasInvoice $invoice, ?string $reason = null): void
    {
        $invoice->refresh();
        $balance = $this->balance($invoice);
        $status = match (true) {
            $balance['due'] === '0.00' => 'paid',
            $invoice->status === 'overdue' => 'overdue',
            $balance['paid'] !== '0.00' => 'partially_paid',
            default => 'issued',
        };
        if ($status !== $invoice->status) {
            $invoice->transitionTo($status, $reason);
        }
    }

    /**
     * @throws ValidationException
     */
    private function requireOpen(SaasInvoice $invoice): void
    {
        if (! in_array($invoice->status, SaasInvoice::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['invoice' => __('subscriptions.invoice_not_open')]);
        }
    }

    /**
     * @param  numeric-string  $amount
     *
     * @throws ValidationException
     */
    private function requireWithinDue(SaasInvoice $invoice, string $amount): void
    {
        $due = $this->balance($invoice)['due'];
        if (bccomp($amount, $due, 2) > 0) {
            throw ValidationException::withMessages(['amount' => __('subscriptions.payment_above_due', ['due' => $due])]);
        }
    }

    /**
     * @return array{paid: numeric-string, due: numeric-string}
     */
    private function balance(SaasInvoice $invoice): array
    {
        /** @var object{paid: numeric-string, due: numeric-string} $row */
        $row = DB::selectOne('select paid, due from saas_invoice_balance(?)', [$invoice->id]);

        return ['paid' => $row->paid, 'due' => $row->due];
    }

    /**
     * The next SAAS-<year>-<number> of the year (four digits at least),
     * under a transaction lock so two issues never take the same one.
     */
    private function nextNumber(CarbonInterface $now): string
    {
        $prefix = 'SAAS-'.$now->format('Y').'-';
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['saas_invoice_no']);
        $last = DB::table('saas_invoices')->whereRaw('invoice_no ~ ?', ['^'.$prefix.'[0-9]+$'])
            ->selectRaw("max(split_part(invoice_no, '-', 3)::int) as last")
            ->value('last');

        return $prefix.str_pad((string) ((int) $last + 1), 4, '0', STR_PAD_LEFT);
    }
}
