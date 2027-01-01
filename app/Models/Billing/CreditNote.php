<?php

namespace App\Models\Billing;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money taken off an issued invoice (V7.64), counted once approved; decided
 * it no longer changes. Reached through its invoice. Written by
 * ManageCreditNotes.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $credit_note_no
 * @property numeric-string $amount
 * @property string $reason
 * @property string $status pending_approval / approved / applied / rejected / void (status_definitions)
 * @property Carbon|null $approved_at filled in by the database, as approved_by
 * @property Carbon $created_at
 * @property Invoice $invoice
 * @property User|null $author null when the reader may not see them, as the approver
 * @property User|null $approver
 */
class CreditNote extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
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
