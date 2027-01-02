<?php

namespace App\Models\Portal;

use App\Models\Billing\Invoice;
use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lets whoever has it open one issued bill without signing in, for 30 days
 * (V7.78). Only the hash of its token is kept. Written by ManageGuestLinks.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $token_hash
 * @property int $use_count days on which it was opened
 * @property string $status active / used_up / expired / revoked (status_definitions); active also after expires_at
 * @property Carbon $expires_at
 * @property Carbon|null $last_used_at the start of the last day it was opened
 * @property Carbon $created_at
 * @property User|null $author null when the reader may not see them
 */
#[Table('guest_access_links')]
class GuestLink extends Model
{
    use HasLifecycle;

    public const string VIEW = 'invoice_view';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /**
     * Where its token opens the bill: after the #, which the browser sends to
     * no server and no log keeps.
     */
    public static function address(string $token): string
    {
        return url('/bill').'#'.$token;
    }

    /**
     * Those that still open their bill.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('status', 'active')->where('expires_at', '>', now());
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
