<?php

namespace App\Actions\Payments;

use App\Actions\Notifications\TellCustomers;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Installations\InstallationAgreement;
use App\Models\Installations\Installment;
use App\Models\Organizations\Organization;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentMethod;
use App\Services\Billing\BillingSteps;
use App\Services\Billing\InvoiceSettlement;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money a gas vendor receives from its customers (owner, 2027-01-01):
 * recorded with payment.record and put on the bills it is meant for, or on
 * the oldest ones first; what is left stays on the payment as an advance.
 * Money for an installation agreement settles the installments that no bill
 * takes, the earliest first, and is never more than those (V7.74).
 * Taken back as a whole with payment.reverse, its bills are due again. The
 * database checks it all again (V7.20, V7.71, V7.72).
 *
 * @phpstan-type Received array{customer_id: int, agreement_id: int|null, amount: numeric-string, method: string, reference: string|null, received_on: string, notes: string|null, allocations: list<array{invoice: string, amount: numeric-string}>|null, repeated: bool}
 */
final class ManagePayments
{
    public function __construct(private readonly BillingSteps $steps, private readonly InvoiceSettlement $settlement, private readonly PaymentAllocations $allocations, private readonly TellCustomers $customers) {}

    /**
     * @param  Received  $received  validated by RecordPaymentRequest
     *
     * @throws ValidationException when the customer has no bill, the day or reference is wrong, it looks recorded already, or more is put on a bill than is due
     */
    public function receive(Building $building, Organization $vendor, array $received): Payment
    {
        return DB::transaction(function () use ($building, $vendor, $received): Payment {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $agreement = $received['agreement_id'] === null ? null
                : InstallationAgreement::query()->collectedBy($building, $vendor->id)->lockForUpdate()->findOrFail($received['agreement_id']);
            $parts = $agreement === null ? null : $this->owedDirectly($agreement, $received['amount']);
            $received['customer_id'] = $agreement->customer_id ?? $received['customer_id'];
            $currency = $agreement->currency ?? $this->billedCurrency($building, $vendor, $received['customer_id']);
            $this->checkDay($building, $vendor, $received['received_on']);
            $this->checkReference($vendor, $received);
            $this->checkRepeated($building, $vendor, $received);

            $payment = new Payment;
            $payment->forceFill([
                'building_id' => $building->id, 'customer_id' => $received['customer_id'], 'payee_organization_id' => $vendor->id, 'billing_mode' => 'authorized_meter_billing',
                'payment_no' => $this->nextNumber($building, $vendor, $received['received_on']), 'amount' => $received['amount'], 'currency' => $currency,
                'method' => $received['method'], 'reference' => $received['reference'], 'notes' => $received['notes'],
                'status' => 'succeeded', 'received_at' => $building->momentOn($received['received_on']),
            ])->save();
            $this->customers->paymentReceived($vendor, $payment);

            if ($parts !== null) {
                $this->settleInstallments($payment, $parts);

                return $payment;
            }
            foreach ($this->shares($this->allocations->openBills($payment), $received) as [$invoice, $amount]) {
                $this->allocations->put($payment, $invoice, $amount);
            }

            return $payment;
        });
    }

    /**
     * @throws ValidationException when it is not a received payment, or the reason is missing
     */
    public function reverse(Building $building, Payment $payment, ?string $reason): void
    {
        DB::transaction(function () use ($building, $payment, $reason): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $this->steps->allow($building, 'payments', $locked->status, 'reversed', $reason);
            if ($locked->refunds()->whereNotIn('status', ['rejected', 'failed'])->exists()) {
                $this->steps->refuse('status', 'payment_has_refund');
            }
            foreach ($locked->allocations()->where('status', 'active')->get() as $allocation) {
                if ($allocation->installation_installment_id !== null) {
                    $allocation->transitionTo('reversed', $reason);
                    $this->allocations->settleInstallment(Installment::query()->lockForUpdate()->findOrFail($allocation->installation_installment_id));

                    continue;
                }
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($allocation->invoice_id);
                if ($invoice->status === 'written_off') {
                    $this->steps->refuse('status', 'bill_written_off');
                }
                $allocation->transitionTo('reversed', $reason);
                $this->settlement->settle($invoice, $reason);
            }
            $locked->transitionTo('reversed', $reason);
        });
    }

    /**
     * Puts what is left of a payment on the customer's oldest bills.
     *
     * @throws ValidationException when nothing is left, or no bill is due
     */
    public function useAdvance(Building $building, Payment $payment): void
    {
        DB::transaction(function () use ($building, $payment): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            if (! $this->allocations->putAdvance(Payment::query()->lockForUpdate()->findOrFail($payment->id))) {
                $this->steps->refuse('payment', 'advance_not_used');
            }
        });
    }

    private function billedCurrency(Building $building, Organization $vendor, int $customerId): string
    {
        $currency = Invoice::query()->billedBy($building, $vendor->id)->where('customer_id', $customerId)
            ->whereNotIn('status', ['draft', 'approved', 'void'])->orderByDesc('id')->value('currency');

        return is_string($currency) ? $currency : $this->steps->refuse('customer_id', 'customer_without_bill');
    }

    /**
     * The installments that no bill takes, when they can take the amount.
     *
     * @param  numeric-string  $amount
     * @return Collection<int, Installment> the earliest first
     */
    private function owedDirectly(InstallationAgreement $agreement, string $amount): Collection
    {
        $parts = $agreement->installments()->owedDirectly()->lockForUpdate()->get();
        $due = '0.00';
        foreach ($parts as $part) {
            $due = bcadd($due, bcsub($part->amount, $part->paid_amount, 2), 2);
        }
        if (bccomp($due, '0', 2) === 0) {
            $this->steps->refuse('agreement_id', 'nothing_owed_directly');
        }
        if (bccomp($amount, $due, 2) > 0) {
            $this->steps->refuse('amount', 'payment_above_installments', ['due' => $due]);
        }

        return $parts;
    }

    /** @param  Collection<int, Installment>  $parts  the earliest first */
    private function settleInstallments(Payment $payment, Collection $parts): void
    {
        $left = $payment->amount;
        foreach ($parts as $part) {
            $due = bcsub($part->amount, $part->paid_amount, 2);
            $amount = bccomp($due, $left, 2) < 0 ? $due : $left;
            if (bccomp($amount, '0', 2) <= 0) {
                return;
            }
            $this->allocations->putOnInstallment($payment, $part, $amount);
            $left = bcsub($left, $amount, 2);
        }
    }

    /**
     * What goes on which bill: as asked, or the oldest first until it is used up.
     *
     * @param  Collection<int, Invoice>  $open  oldest first
     * @param  Received  $received
     * @return list<array{Invoice, numeric-string}>
     */
    private function shares(Collection $open, array $received): array
    {
        $left = $received['amount'];
        $shares = [];
        if ($received['allocations'] === null) {
            foreach ($open as $invoice) {
                $due = $invoice->balance()['due'];
                $amount = bccomp($due, $left, 2) < 0 ? $due : $left;
                if (bccomp($amount, '0', 2) > 0) {
                    $shares[] = [$invoice, $amount];
                    $left = bcsub($left, $amount, 2);
                }
            }

            return $shares;
        }

        foreach ($received['allocations'] as $index => $asked) {
            $invoice = $open->firstWhere('public_id', $asked['invoice']);
            if ($invoice === null) {
                $this->steps->refuse("allocations.{$index}.invoice", 'bill_not_open');
            }
            $due = $invoice->balance()['due'];
            if (bccomp($asked['amount'], $due, 2) > 0) {
                $this->steps->refuse("allocations.{$index}.amount", 'payment_above_due', ['due' => $due]);
            }
            $left = bcsub($left, $asked['amount'], 2);
            $shares[] = [$invoice, $asked['amount']];
        }
        if (bccomp($left, '0', 2) < 0) {
            $this->steps->refuse('allocations', 'allocated_above_payment');
        }

        return $shares;
    }

    private function checkDay(Building $building, Organization $vendor, string $day): void
    {
        if ($day > now($building->timezone)->toDateString()) {
            $this->steps->refuse('received_on', 'received_in_future');
        }
        $since = $building->vendorAssignments()->live()->where('vendor_organization_id', $vendor->id)->min('valid_from');
        if (is_string($since) && $day < substr($since, 0, 10)) {
            $this->steps->refuse('received_on', 'received_before_supply');
        }
    }

    /** @param  Received  $received */
    private function checkReference(Organization $vendor, array $received): void
    {
        if ($received['reference'] === null) {
            if (PaymentMethod::query()->whereKey($received['method'])->whereNotIn('method_type', ['cash', 'other'])->exists()) {
                $this->steps->refuse('reference', 'reference_needed');
            }

            return;
        }
        $used = Payment::query()->live()->where('payee_organization_id', $vendor->id)->where('method', $received['method'])
            ->whereNotIn('status', ['failed', 'reversed'])->whereRaw('upper(btrim(reference)) = upper(btrim(?))', [$received['reference']])->value('payment_no');
        if (is_string($used)) {
            $this->steps->refuse('reference', 'reference_used', ['payment' => $used]);
        }
    }

    /**
     * The same amount of the same customer on the same day is asked about once.
     *
     * @param  Received  $received
     */
    private function checkRepeated(Building $building, Organization $vendor, array $received): void
    {
        if ($received['repeated']) {
            return;
        }
        $same = Payment::query()->collectedBy($building, $vendor->id)->where('customer_id', $received['customer_id'])->where('amount', $received['amount'])
            ->where('status', 'succeeded')->whereRaw('(received_at at time zone ?)::date = ?', [$building->timezone, $received['received_on']])->value('payment_no');
        if (is_string($same)) {
            $this->steps->refuse('repeated', 'payment_repeated', ['payment' => $same]);
        }
    }

    /** Building and year, such as PT1/R2027/0001; unique within the vendor, all of whose payments it can see. */
    private function nextNumber(Building $building, Organization $vendor, string $day): string
    {
        $prefix = sprintf('%s/R%s/', $building->code, substr($day, 0, 4));
        // Two buildings of different owners may have the same code.
        DB::select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['payment_no', "{$vendor->id}:{$prefix}"]);
        $last = (int) Payment::query()->where('payee_organization_id', $vendor->id)->whereRaw('starts_with(payment_no, ?)', [$prefix])
            ->max(DB::raw("split_part(payment_no, '/', 3)::int"));

        return $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}
