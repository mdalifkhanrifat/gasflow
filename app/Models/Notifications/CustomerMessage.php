<?php

namespace App\Models\Notifications;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use App\Models\Notifications\Concerns\SentOnce;
use App\Models\Payments\Payment;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A message to a customer about a bill or a payment: one per event and
 * channel, of the organization that collects it (V7.79). Written by
 * DeliverCustomerMessage.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $customer_id
 * @property int|null $invoice_id
 * @property int|null $payment_id
 * @property string $channel sms / email
 * @property string $event_code
 * @property string $recipient the phone or email it goes to
 * @property string|null $subject
 * @property string $message
 * @property string $status queued / sending / sent / delivered / failed / cancelled (status_definitions)
 * @property Carbon|null $sent_at
 * @property string|null $provider_reference
 * @property string|null $error_message
 * @property Carbon $created_at
 * @property Invoice|null $invoice
 * @property Payment|null $payment
 */
#[Table('notifications')]
class CustomerMessage extends Model
{
    use HasLifecycle, SentOnce;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /**
     * Those the organization sent about its bills and payments in the building.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function sentIn(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->where('organization_id', $organizationId)->where(fn (Builder $about) => $about
            ->whereIn('invoice_id', Invoice::query()->billedBy($building, $organizationId)->select('id'))
            ->orWhereIn('payment_id', Payment::query()->collectedBy($building, $organizationId)->select('payments.id')));
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
