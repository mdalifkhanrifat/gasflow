<?php

namespace App\Models\Payments;

use App\Models\Billing\BillingSetting;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Money a gas vendor received from a customer (V7.71). Received it no longer
 * changes, only its status. Reached through its building:
 * BuildingPolicy::viewBilling(). Written by ManagePayments.
 *
 * @property int $id
 * @property string $public_id
 * @property int $building_id
 * @property int $customer_id
 * @property string $billing_mode
 * @property int $payee_organization_id the gas vendor that collected it
 * @property string $payment_no unique within the vendor
 * @property numeric-string $amount
 * @property string $currency
 * @property string $method a code of payment_method_catalog
 * @property string|null $reference of the bank or wallet
 * @property string $status initiated / pending / succeeded / failed / reversed / refunded (status_definitions)
 * @property Carbon|null $received_at
 * @property string|null $notes
 * @property string|null $customer_name with names(), as the next two
 * @property string|null $vendor_name
 * @property numeric-string|null $allocated_amount
 * @property numeric-string|null $unallocated_amount neither on bills nor asked back
 * @property User|null $receiver null when the reader may not see them
 */
class Payment extends Model
{
    use HasLifecycle, HasPublicId;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    /**
     * Those the organization may read in the building: every vendor's for the
     * building's owner, its own for a vendor.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->live()->where('payments.building_id', $building->id)->where('payments.billing_mode', BillingSetting::VENDOR_BILLING)
            ->when($building->tenant_organization_id !== $organizationId, fn (Builder $own) => $own->where('payments.payee_organization_id', $organizationId));
    }

    /**
     * Those the organization collected in the building: what it may change.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function collectedBy(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->readableIn($building, $organizationId)->where('payments.payee_organization_id', $organizationId);
    }

    /**
     * With its vendor, its customer as the latest bill names them, whose own
     * record a vendor cannot read, and what is on bills.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function names(Builder $query): void
    {
        $query->addSelect(['payments.*', DB::raw('(select v.name from gas_vendor_directory() v where v.id = payments.payee_organization_id) as vendor_name')])
            ->addSelect(['customer_name' => Invoice::query()->select('customer_name_snapshot')->whereColumn('customer_id', 'payments.customer_id')
                ->whereColumn('building_id', 'payments.building_id')->orderByDesc('id')->limit(1)])
            ->selectRaw('(select b.unallocated from payment_balance(payments.id) b) as unallocated_amount')
            ->withSum(['allocations as allocated_amount' => fn (Builder $allocation) => $allocation->where('status', 'active')], 'amount');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->where('is_deleted', false)->orderBy('id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->where('is_deleted', false)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
