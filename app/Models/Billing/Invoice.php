<?php

namespace App\Models\Billing;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use App\Services\Billing\Bill;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The bill of one customer for one meter in a billing cycle (V7.62). Names,
 * readings and rates are kept as they were; once approved nothing it bills
 * changes. Seen by who collects it and the building's owner. Reached through
 * its building: BuildingPolicy::viewBilling(). Written by CalculateBills.
 *
 * @property int $id
 * @property string $public_id
 * @property int $billing_cycle_id
 * @property int $customer_id
 * @property int|null $meter_occupancy_assignment_id whom the meter was billed to
 * @property int $segment_no more than one only when several vendors supplied the days
 * @property string $invoice_no
 * @property string $gas_vendor_name_snapshot
 * @property string $customer_name_snapshot
 * @property string $flat_code_snapshot
 * @property string|null $meter_number_snapshot
 * @property BillingCycle $cycle
 * @property string $unit_snapshot
 * @property string|null $previous_reading
 * @property string|null $current_reading
 * @property string $consumption
 * @property string $currency
 * @property string $subtotal
 * @property string $tax_total
 * @property string $discount_total
 * @property string $credit_total
 * @property numeric-string $total
 * @property string $status draft / approved / issued / partially_paid / paid / overdue / written_off / void (status_definitions)
 * @property Carbon|null $issued_at
 * @property Carbon|null $due_at
 * @property Carbon|null $written_off_at
 */
class Invoice extends Model
{
    use HasLifecycle, HasPublicId;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'due_at' => 'datetime', 'written_off_at' => 'datetime'];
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
        $query->live()->where('building_id', $building->id)->where('billing_mode', BillingSetting::VENDOR_BILLING)
            ->when($building->tenant_organization_id !== $organizationId,
                fn (Builder $own) => $own->where('gas_vendor_organization_id', $organizationId));
    }

    /**
     * Those the organization bills in the building: what it may change.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function billedBy(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->live()->where('building_id', $building->id)->where('billing_mode', BillingSetting::VENDOR_BILLING)
            ->where('gas_vendor_organization_id', $organizationId);
    }

    /**
     * Those the organization bills in any of these buildings.
     *
     * @param  Builder<static>  $query
     * @param  list<int>  $buildingIds
     */
    #[Scope]
    protected function billedIn(Builder $query, array $buildingIds, int $organizationId): void
    {
        $query->live()->whereIn('building_id', $buildingIds)->where('billing_mode', BillingSetting::VENDOR_BILLING)
            ->where('gas_vendor_organization_id', $organizationId);
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** @return BelongsTo<BillingCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class, 'billing_cycle_id');
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->where('is_deleted', false)->orderBy('id');
    }

    /** @return HasMany<CreditNote, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class)->orderBy('id');
    }

    /** @return HasMany<BillingDispute, $this> */
    public function disputes(): HasMany
    {
        return $this->hasMany(BillingDispute::class)->orderBy('id');
    }

    /**
     * What approved credit notes and payments leave of it.
     *
     * @return array{credited: numeric-string, paid: numeric-string, due: numeric-string}
     */
    public function balance(): array
    {
        /** @var object{credited: numeric-string, paid: numeric-string, due: numeric-string} $balance */
        $balance = DB::selectOne('select credited, paid, due from invoice_balance(?)', [$this->id]);

        return ['credited' => $balance->credited, 'paid' => $balance->paid, 'due' => $balance->due];
    }

    /**
     * Those whose shownStatus() is one of these.
     *
     * @param  Builder<static>  $query
     * @param  list<string>  $statuses
     */
    #[Scope]
    protected function shownAs(Builder $query, array $statuses): void
    {
        $query->whereRaw("case when status in ('issued', 'partially_paid') and due_at < ? then 'overdue' else status end = any (?)",
            [now(), '{'.implode(',', array_map(fn (string $status): string => '"'.addcslashes($status, '"\\').'"', $statuses)).'}']);
    }

    /** Its status, or overdue once its due day has passed with something still due (owner, 2027-01-01). */
    public function shownStatus(): string
    {
        return in_array($this->status, ['issued', 'partially_paid'], true) && $this->due_at?->isPast() ? 'overdue' : $this->status;
    }

    /** The place it takes in its cycle, as Bill::place(). */
    public function place(): string
    {
        return $this->meter_occupancy_assignment_id.'/'.$this->segment_no;
    }

    /**
     * Whether it bills exactly what the calculation gives now. Load its lines.
     */
    public function says(Bill $bill): bool
    {
        $lines = $this->lines->map(fn (InvoiceLine $line, int $index): array => self::stored($line, $bill->lines[$index] ?? []))->all();

        return self::stored($this, $bill->invoice) === $bill->invoice && $lines === $bill->lines;
    }

    /**
     * @param  array<string, int|string|null>  $wanted
     * @return array<string, mixed> the same columns as the database gives them
     */
    private static function stored(Model $record, array $wanted): array
    {
        $raw = $record->getRawOriginal();

        return array_map(fn (string $column): mixed => $raw[$column], array_combine(array_keys($wanted), array_keys($wanted)));
    }
}
