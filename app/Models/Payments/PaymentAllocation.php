<?php

namespace App\Models\Payments;

use App\Models\Billing\Invoice;
use App\Models\Concerns\HasLifecycle;
use App\Models\Installations\Installment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a payment settles of an invoice (V7.20), or of an installment that no
 * bill takes (V7.74). Written once; taken back it
 * is reversed. Written by ManagePayments.
 *
 * @property int $id
 * @property int|null $invoice_id
 * @property int|null $installation_installment_id
 * @property numeric-string $amount
 * @property string $status active / reversed (status_definitions)
 * @property CarbonInterface $allocated_at
 * @property Invoice|null $invoice
 * @property Installment|null $installment
 */
class PaymentAllocation extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['allocated_at' => 'datetime'];
    }

    /** @return BelongsTo<Installment, $this> */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(Installment::class, 'installation_installment_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
