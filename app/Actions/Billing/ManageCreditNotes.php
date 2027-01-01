<?php

namespace App\Actions\Billing;

use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Billing\BillingSteps;
use App\Services\Billing\InvoiceSettlement;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes money off an issued invoice (owner, 2027-01-01): a credit note is
 * written with its reason (billing.manage) and counts once it is approved
 * (credit_note.approve), never for more than the invoice has left after
 * others. What of it was paid already goes back to its payments as an
 * advance. An approved one is voided with a reason. The invoice itself stays as it was
 * issued; its status follows what is due (InvoiceSettlement).
 */
final class ManageCreditNotes
{
    private const array CREDITABLE = ['issued', 'partially_paid', 'paid', 'overdue'];

    public function __construct(private readonly BillingSteps $steps, private readonly InvoiceSettlement $settlement, private readonly PaymentAllocations $allocations) {}

    /**
     * @param  numeric-string  $amount
     *
     * @throws ValidationException when the invoice is not issued, or has less left
     */
    public function raise(Building $building, Invoice $invoice, string $amount, string $reason): CreditNote
    {
        return DB::transaction(function () use ($building, $invoice, $amount, $reason): CreditNote {
            $locked = $this->lock($building, $invoice->id);
            $this->check($locked, $amount, 'amount');

            $note = new CreditNote;
            $note->forceFill([
                'invoice_id' => $locked->id, 'amount' => $amount, 'reason' => $reason,
                // Its invoice's number is unique, and locked here.
                'credit_note_no' => $locked->invoice_no.'/C'.($locked->creditNotes()->count() + 1),
            ])->save();

            return $note->refresh();
        });
    }

    /**
     * @throws ValidationException when it may not move there, or more would be credited than it has left
     */
    public function move(Building $building, CreditNote $note, string $status, ?string $reason): void
    {
        DB::transaction(function () use ($building, $note, $status, $reason): void {
            $invoice = $this->lock($building, $note->invoice_id);
            $locked = $invoice->creditNotes()->lockForUpdate()->findOrFail($note->id);
            $this->steps->allow($building, 'credit_notes', $locked->status, $status, $reason);
            if ($status === 'approved') {
                $this->check($invoice, $locked->amount, 'status');
                $this->allocations->release($invoice, bcsub($locked->amount, $invoice->balance()['due'], 2), $locked->reason);
            } elseif ($status === 'void' && $invoice->status === 'written_off') {
                $this->steps->refuse('status', 'bill_written_off');
            }
            $locked->transitionTo($status, $reason);
            $this->settlement->settle($invoice, $reason);
        });
    }

    private function lock(Building $building, int $invoiceId): Invoice
    {
        DB::select('select lock_billing_timeline(?)', [$building->id]);

        return Invoice::query()->where('building_id', $building->id)->lockForUpdate()->findOrFail($invoiceId);
    }

    /** @param  numeric-string  $amount */
    private function check(Invoice $invoice, string $amount, string $field): void
    {
        if (! in_array($invoice->status, self::CREDITABLE, true)) {
            $this->steps->refuse($field, 'not_issued');
        }
        ['due' => $due, 'paid' => $paid] = $invoice->balance();
        $most = bcadd($due, $paid, 2);
        if (bccomp($amount, $most, 2) > 0) {
            $this->steps->refuse($field, 'credit_above_due', ['due' => $most]);
        }
    }
}
