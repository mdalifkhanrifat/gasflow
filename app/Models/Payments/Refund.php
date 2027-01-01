<?php

namespace App\Models\Payments;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money of a payment given back to its customer (V7.73): asked for, approved
 * or rejected, then given. From the request on it is no advance any more.
 * Written by ManageRefunds.
 *
 * @property int $id
 * @property int $payment_id
 * @property string $refund_no its payment's number with /F1, /F2…
 * @property numeric-string $amount
 * @property string $reason
 * @property string $status requested / approved / processing / completed / failed / rejected (status_definitions)
 * @property string|null $method a code of payment_method_catalog, once given
 * @property string|null $provider_reference of the bank or wallet
 * @property Carbon|null $processed_at when it was given
 * @property Carbon $created_at
 * @property Carbon|null $approved_at
 * @property Payment $payment
 * @property User|null $author null when the reader may not see them, as the approver
 * @property User|null $approver
 */
class Refund extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['processed_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
