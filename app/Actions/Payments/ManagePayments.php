<?php

namespace App\Actions\Payments;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAllocation;
use App\Models\Payments\PaymentMethod;
use App\Services\Billing\BillingSteps;
use App\Services\Billing\InvoiceSettlement;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money a gas vendor receives from its customers (owner, 2027-01-01):
 * recorded with payment.record and put on the bills it is meant for, or on
 * the oldest ones first; what is left stays on the payment as an advance.
 * Taken back as a whole with payment.reverse, its bills are due again. The
 * database checks it all again (V7.20, V7.71, V7.72).
 *
 * @phpstan-type Received array{customer_id: int, amount: numeric-string, method: string, reference: string|null, received_on: string, notes: string|null, allocations: list<array{invoice: string, amount: numeric-string}>|null, repeated: bool}
 */
final class ManagePayments
{
    private const array OPEN = ['issued', 'partially_paid', 'overdue'];

    public function __construct(private readonly BillingSteps $steps, private readonly InvoiceSettlement $settlement) {}

    /**
     * @param  Received  $received  validated by RecordPaymentRequest
     *
     * @throws ValidationException when the customer has no bill, the day or reference is wrong, it looks recorded already, or more is put on a bill than is due
     */
    public function receive(Building $building, Organization $vendor, array $received): Payment
    {
        return DB::transaction(function () use ($building, $vendor, $received): Payment {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $bills = Invoice::query()->billedBy($building, $vendor->id)->where('customer_id', $received['customer_id'])->whereNotIn('status', ['draft', 'approved', 'void']);
            $currency = (clone $bills)->orderByDesc('id')->value('currency');
            if (! is_string($currency)) {
                $this->steps->refuse('customer_id', 'customer_without_bill');
            }
            $this->checkDay($building, $vendor, $received['received_on']);
            $this->checkReference($vendor, $received);
            $this->checkRepeated($building, $vendor, $received);

            $payment = new Payment;
            $payment->forceFill([
                'building_id' => $building->id, 'customer_id' => $received['customer_id'], 'payee_organization_id' => $vendor->id, 'billing_mode' => 'authorized_meter_billing',
                'payment_no' => $this->nextNumber($building, $vendor, $received['received_on']), 'amount' => $received['amount'], 'currency' => $currency,
                'method' => $received['method'], 'reference' => $received['reference'], 'notes' => $received['notes'],
                'status' => 'succeeded', 'received_at' => $this->receivedAt($building, $received['received_on']),
            ])->save();

            $open = $bills->whereIn('status', self::OPEN)->where('currency', $currency)->orderBy('due_at')->orderBy('id')->lockForUpdate()->get();
            foreach ($this->shares($open, $received) as [$invoice, $amount]) {
                $this->allocate($payment, $invoice, $amount);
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
            foreach ($locked->allocations()->where('status', 'active')->get() as $allocation) {
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($allocation->invoice_id);
                $allocation->transitionTo('reversed', $reason);
                $this->settlement->settle($invoice, $reason);
            }
            $locked->transitionTo('reversed', $reason);
        });
    }

    private function allocate(Payment $payment, Invoice $invoice, string $amount): void
    {
        (new PaymentAllocation)->forceFill([
            'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'building_id' => $payment->building_id, 'customer_id' => $payment->customer_id,
            'billing_mode' => $payment->billing_mode, 'amount' => $amount, 'allocated_by' => auth()->id(),
        ])->save();
        $this->settlement->settle($invoice);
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

    /** Now for today, noon in the building for an earlier day. */
    private function receivedAt(Building $building, string $day): CarbonInterface
    {
        return $day === now($building->timezone)->toDateString() ? now()->startOfSecond() : Carbon::parse("{$day} 12:00", $building->timezone)->utc();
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
