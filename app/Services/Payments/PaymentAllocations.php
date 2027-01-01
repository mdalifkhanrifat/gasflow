<?php

namespace App\Services\Payments;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Installations\Installment;
use App\Models\Organizations\Organization;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAllocation;
use App\Services\Billing\InvoiceSettlement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts received money on bills and takes it off again, each bill and its
 * installments following at once. Called in a transaction that holds
 * lock_billing_timeline() of the building; the database checks the amounts.
 */
final class PaymentAllocations
{
    public function __construct(private readonly InvoiceSettlement $settlement) {}

    /** @param  numeric-string  $amount */
    public function put(Payment $payment, Invoice $invoice, string $amount): void
    {
        (new PaymentAllocation)->forceFill([
            'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'building_id' => $payment->building_id, 'customer_id' => $payment->customer_id,
            'billing_mode' => $payment->billing_mode, 'amount' => $amount, 'allocated_by' => auth()->id(),
        ])->save();
        $this->settlement->settle($invoice);
    }

    /** @param  numeric-string  $amount */
    public function putOnInstallment(Payment $payment, Installment $part, string $amount): void
    {
        (new PaymentAllocation)->forceFill([
            'payment_id' => $payment->id, 'installation_installment_id' => $part->id, 'building_id' => $payment->building_id, 'customer_id' => $payment->customer_id,
            'billing_mode' => $payment->billing_mode, 'amount' => $amount, 'allocated_by' => auth()->id(),
        ])->save();
        $this->settleInstallment($part);
    }

    /** An installment without a bill says what the payments put on it. */
    public function settleInstallment(Installment $part): void
    {
        /** @var numeric-string $paid */
        $paid = bcadd((string) PaymentAllocation::query()->where('installation_installment_id', $part->id)->where('status', 'active')->sum('amount'), '0', 2);
        // It may still name the line of a void bill.
        $part->forceFill(['invoice_line_id' => null, 'paid_amount' => $paid, 'status' => match (true) {
            bccomp($paid, $part->amount, 2) === 0 => 'paid',
            bccomp($paid, '0', 2) > 0 => 'partially_paid',
            default => 'scheduled',
        }])->save();
    }

    /**
     * The customer's bills that the payment may settle, the oldest first.
     *
     * @return Collection<int, Invoice>
     */
    public function openBills(Payment $payment): Collection
    {
        return Invoice::query()->live()->where('building_id', $payment->building_id)->where('billing_mode', $payment->billing_mode)
            ->where('gas_vendor_organization_id', $payment->payee_organization_id)->where('customer_id', $payment->customer_id)->where('currency', $payment->currency)
            ->whereIn('status', ['issued', 'partially_paid', 'overdue'])->orderBy('due_at')->orderBy('id')->lockForUpdate()->get();
    }

    /** Puts what is left of a payment on the oldest bills; false when nothing could be. */
    public function putAdvance(Payment $payment): bool
    {
        if ($payment->status !== 'succeeded') {
            return false;
        }
        /** @var numeric-string $left */
        $left = DB::scalar('select unallocated from payment_balance(?)', [$payment->id]);
        $used = false;
        foreach ($this->openBills($payment) as $invoice) {
            $due = $invoice->balance()['due'];
            $amount = bccomp($due, $left, 2) < 0 ? $due : $left;
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }
            $left = bcsub($left, $amount, 2);
            // A payment is on a bill once: more of it replaces what was there.
            $before = $payment->allocations()->where('status', 'active')->where('invoice_id', $invoice->id)->first();
            if ($before !== null) {
                $before->transitionTo('reversed', 'More of the payment is put on this bill');
                $amount = bcadd($amount, $before->amount, 2);
            }
            $this->put($payment, $invoice, $amount);
            $used = true;
        }

        return $used;
    }

    /**
     * Puts the advances of these customers on their bills, the oldest payment first.
     *
     * @param  list<int>  $customerIds
     */
    public function useAdvances(Building $building, Organization $vendor, array $customerIds): void
    {
        Payment::query()->collectedBy($building, $vendor->id)->where('status', 'succeeded')->whereIn('customer_id', $customerIds)
            ->whereRaw('(select b.unallocated from payment_balance(payments.id) b) > 0')->orderBy('received_at')->orderBy('id')->lockForUpdate()->get()
            ->each(fn (Payment $payment) => $this->putAdvance($payment));
    }

    /**
     * Takes money off a bill, the latest first; it stays on its payments as
     * an advance.
     *
     * @param  numeric-string  $amount  nothing when it is not above zero
     */
    public function release(Invoice $invoice, string $amount, string $reason): void
    {
        $latest = PaymentAllocation::query()->where('invoice_id', $invoice->id)->where('status', 'active')->where('is_deleted', false)->orderByDesc('id')->lockForUpdate()->get();
        foreach ($latest as $allocation) {
            if (bccomp($amount, '0', 2) <= 0) {
                return;
            }
            $allocation->transitionTo('reversed', $reason);
            $this->settlement->settle($invoice, $reason);
            $rest = bcsub($allocation->amount, $amount, 2);
            if (bccomp($rest, '0', 2) > 0) {
                $this->put(Payment::query()->findOrFail($allocation->payment_id), $invoice, $rest);
            }
            $amount = bcsub($amount, $allocation->amount, 2);
        }
    }
}
