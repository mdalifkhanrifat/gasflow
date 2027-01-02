<?php

namespace App\Services\Payments;

use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAllocation;
use App\Models\Payments\Refund;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What a customer owes in a building and how it came to that: the issued
 * bills, approved credit notes, received payments, refunds given, installments
 * paid without a bill and write-offs that the organization may read there, with the balance after each. Below zero it is an advance.
 *
 * @phpstan-type Move array{kind: 'invoice'|'credit_note'|'payment'|'refund'|'installment'|'write_off', at: string, no: string, id: string, vendor: string|null, amount: numeric-string}
 * @phpstan-type Entry array{kind: string, at: string, no: string, id: string, vendor: string|null, amount: numeric-string, balance: numeric-string}
 */
final class CustomerAccount
{
    /** Statuses of a bill the customer does not owe. */
    public const array NOT_BILLED = ['draft', 'approved', 'void'];

    /**
     * @param  bool  $collected  only what the organization itself collects, also for the building's owner
     * @return array{customer: array{id: int, name: string, flat: string|null}, currency: string, billed: numeric-string, credited: numeric-string, paid: numeric-string, refunded: numeric-string, installments: numeric-string, written_off: numeric-string, balance: numeric-string, entries: list<Entry>}|null null when nothing was billed or paid there
     */
    public function of(Building $building, int $customerId, ?int $organizationId, bool $collected = false): ?array
    {
        $bills = Invoice::query()->{$collected ? 'billedBy' : 'readableIn'}($building, $organizationId)->where('customer_id', $customerId)->whereNotIn('status', self::NOT_BILLED)
            ->with(['creditNotes' => fn ($notes) => $notes->whereIn('status', ['approved', 'applied'])->where('is_deleted', false)])->orderBy('id')->get();
        $payments = Payment::query()->{$collected ? 'collectedBy' : 'readableIn'}($building, $organizationId)->where('customer_id', $customerId)->whereIn('status', ['succeeded', 'refunded'])
            ->with(['refunds' => fn ($refunds) => $refunds->where('status', 'completed'),
                'allocations' => fn ($shares) => $shares->where('status', 'active')->whereNotNull('installation_installment_id')->with('installment.agreement')])->names()->get();
        $latest = $bills->last();
        $paid = $payments->last();
        if ($latest === null && $paid === null) {
            return null;
        }

        /** @var Collection<int, Move> $moves */
        $moves = $bills->map(fn (Invoice $bill): array => $this->move('invoice', $bill->issued_at, $bill->invoice_no, $bill->public_id, $bill->gas_vendor_name_snapshot, $bill->total))
            ->concat($bills->flatMap(fn (Invoice $bill): Collection => $bill->creditNotes->toBase()->map(fn (CreditNote $note): array => $this->move('credit_note', $note->approved_at, $note->credit_note_no, $bill->public_id, $bill->gas_vendor_name_snapshot, bcmul($note->amount, '-1', 2)))))
            ->concat($payments->toBase()->map(fn (Payment $payment): array => $this->move('payment', $payment->received_at, $payment->payment_no, $payment->public_id, $payment->vendor_name, bcmul($payment->amount, '-1', 2))))
            ->concat($payments->flatMap(fn (Payment $payment): Collection => $payment->refunds->toBase()->map(fn (Refund $refund): array => $this->move('refund', $refund->processed_at, $refund->refund_no, $payment->public_id, $payment->vendor_name, $refund->amount))))
            // No bill charges these, so they count from when they are paid.
            ->concat($payments->flatMap(fn (Payment $payment): Collection => $payment->allocations->toBase()->map(fn (PaymentAllocation $share): array => $this->move('installment', $share->allocated_at, "{$share->installment?->agreement?->agreement_no}/{$share->installment?->installment_no}", $payment->public_id, $payment->vendor_name, $share->amount))))
            ->concat($bills->where('status', 'written_off')->toBase()->map(fn (Invoice $bill): array => $this->move('write_off', $bill->written_off_at, $bill->invoice_no, $bill->public_id, $bill->gas_vendor_name_snapshot, bcmul($bill->balance()['due'], '-1', 2))))
            ->sortBy('at')->values();

        $balance = '0.00';
        $sums = ['invoice' => '0.00', 'credit_note' => '0.00', 'payment' => '0.00', 'refund' => '0.00', 'installment' => '0.00', 'write_off' => '0.00'];
        $entries = [];
        foreach ($moves as $move) {
            $balance = bcadd($balance, $move['amount'], 2);
            $sums[$move['kind']] = bcadd($sums[$move['kind']], $move['amount'], 2);
            $entries[] = [...$move, 'balance' => $balance];
        }

        return [
            'customer' => ['id' => $customerId, 'name' => $latest->customer_name_snapshot ?? $paid->customer_name ?? '', 'flat' => $latest?->flat_code_snapshot],
            'currency' => $latest->currency ?? $paid->currency ?? 'BDT',
            'billed' => $sums['invoice'], 'credited' => bcsub('0', $sums['credit_note'], 2), 'paid' => bcsub('0', $sums['payment'], 2),
            'refunded' => $sums['refund'], 'installments' => $sums['installment'], 'written_off' => bcsub('0', $sums['write_off'], 2), 'balance' => $balance, 'entries' => array_reverse($entries),
        ];
    }

    /**
     * @param  'invoice'|'credit_note'|'payment'|'refund'|'installment'|'write_off'  $kind
     * @param  numeric-string  $amount
     * @return Move
     */
    private function move(string $kind, ?CarbonInterface $at, string $no, string $id, ?string $vendor, string $amount): array
    {
        return ['kind' => $kind, 'at' => $at?->utc()->toIso8601String() ?? '', 'no' => $no, 'id' => $id, 'vendor' => $vendor, 'amount' => $amount];
    }
}
