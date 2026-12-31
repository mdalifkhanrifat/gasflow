<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use App\Models\Metering\MeterHandover;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Who lives in or answers for a flat for a time (design 01 §4.1, V7.49):
 * active, then ended or cancelled for good. Flat, customer, type and first
 * day never change; the last day is written once. One primary contact per
 * flat at a time. History, never deleted. Reached only through its flat:
 * BuildingPolicy::viewOccupancy() and manageOccupancy().
 *
 * @property int $id
 * @property int $flat_id
 * @property int $customer_id a customer of the organization that placed it
 * @property string $occupancy_type owner / tenant / authorized_contact
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to the last day; null: open-ended
 * @property bool $is_primary_contact
 * @property string $status active / ended / cancelled (status_definitions)
 * @property Carbon|null $created_at
 * @property string|null $customer_public_id with withCustomer(): null when row-level security hides the customer
 * @property string|null $customer_code with withCustomer()
 * @property string|null $customer_name with withCustomer()
 */
class FlatOccupancy extends Model
{
    use HasLifecycle;

    public const TYPES = ['owner', 'tenant', 'authorized_contact'];

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date', 'is_primary_contact' => 'boolean'];
    }

    /** @return BelongsTo<Flat, $this> */
    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    /** @return HasMany<MeterHandover, $this> */
    public function handovers(): HasMany
    {
        return $this->hasMany(MeterHandover::class);
    }

    /**
     * The meter billed to it now: one at most, as a flat has one meter.
     *
     * @return HasOne<MeterHandover, $this, MeterHandover|null>
     */
    public function openHandover(): HasOne
    {
        return $this->hasOne(MeterHandover::class)->standing()->whereNull('valid_to');
    }

    /**
     * With the customer's public id, code and name, as far as the reader
     * sees the customer (its own organization's).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withCustomer(Builder $query): void
    {
        $query->leftJoin('customers as customer', 'customer.id', '=', 'flat_occupancies.customer_id')
            ->select('flat_occupancies.*', 'customer.public_id as customer_public_id',
                'customer.customer_code as customer_code', 'customer.full_name as customer_name');
    }
}
