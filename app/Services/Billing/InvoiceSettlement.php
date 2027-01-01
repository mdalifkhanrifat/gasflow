<?php

namespace App\Services\Billing;

use App\Models\Billing\Invoice;
use App\Models\Installations\Installment;
use Illuminate\Support\Facades\DB;

/**
 * Brings an invoice, and the installments on it, to the status that its
 * payments and credit notes give (V7.20, V7.72). Called in the transaction
 * that changed those, with the invoice locked; the database checks both at
 * COMMIT. Overdue is not written: Invoice::shownStatus() tells it by the day.
 */
final class InvoiceSettlement
{
    public function settle(Invoice $invoice, ?string $reason = null): void
    {
        if ($invoice->status === 'written_off') {
            return;
        }
        ['paid' => $paid, 'due' => $due] = $invoice->balance();
        $status = match (true) {
            // Also when a credit note took it all: nothing is due.
            bccomp($due, '0', 2) === 0 => 'paid',
            $invoice->status === 'overdue' => 'overdue',
            bccomp($paid, '0', 2) > 0 => 'partially_paid',
            default => 'issued',
        };
        if ($status !== $invoice->status) {
            $invoice->transitionTo($status, $reason);
        }
        $this->settleInstallments($invoice);
    }

    private function settleInstallments(Invoice $invoice): void
    {
        /** @var list<object{installment_id: int, settled: numeric-string}> $shares */
        $shares = DB::select('select installment_id, settled from invoice_installment_shares(?)', [$invoice->id]);
        foreach ($shares as $share) {
            $part = Installment::query()->findOrFail($share->installment_id);
            $part->forceFill(['paid_amount' => $share->settled, 'status' => match (true) {
                bccomp($share->settled, $part->amount, 2) === 0 => 'paid',
                bccomp($share->settled, '0', 2) > 0 => 'partially_paid',
                default => 'invoiced',
            }])->save();
        }
    }
}
