<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A payment on a SaaS invoice (V7.37): pending, then succeeded or failed (a
 * succeeded one may be refunded); fixed once decided, in the invoice's
 * currency, by a method of payment_method_catalog. Only succeeded payments
 * count toward the invoice's balance.
 *
 * @property int $id
 * @property int $saas_invoice_id
 * @property string $amount
 * @property string $currency
 * @property string $method
 * @property string|null $provider_reference
 * @property string $status pending / succeeded / failed / refunded
 * @property Carbon|null $paid_at
 * @property Carbon $created_at
 */
class SaasPayment extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SaasInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SaasInvoice::class, 'saas_invoice_id');
    }
}
