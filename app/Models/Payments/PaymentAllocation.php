<?php

namespace App\Models\Payments;

use App\Models\Billing\Invoice;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a payment settles of an invoice (V7.20). Written once; taken back it
 * is reversed. Written by ManagePayments.
 *
 * @property int $id
 * @property int $invoice_id
 * @property numeric-string $amount
 * @property string $status active / reversed (status_definitions)
 * @property Invoice $invoice
 */
class PaymentAllocation extends Model
{
    use HasLifecycle;

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
