<?php

namespace App\Models\Billing;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What the customer of an issued invoice objects to (V7.64), and the answer.
 * Ended, it no longer changes. Reached through its invoice. Written by
 * ManageDisputes.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $dispute_no
 * @property value-of<self::CATEGORIES> $category
 * @property string $description
 * @property string $status open / investigating / resolved / rejected / closed (status_definitions)
 * @property string|null $resolution the answer, once it ended
 * @property Carbon|null $resolved_at filled in by the database
 * @property Carbon $created_at
 * @property Invoice $invoice
 * @property User|null $author null when the reader may not see them
 */
class BillingDispute extends Model
{
    use HasLifecycle;

    public const array CATEGORIES = ['reading', 'rate', 'charge', 'customer', 'other'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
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
}
