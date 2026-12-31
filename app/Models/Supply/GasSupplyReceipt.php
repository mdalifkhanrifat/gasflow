<?php

namespace App\Models\Supply;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Gas its vendor bought for a building on one day (V7.58). Entered as a
 * draft; once recorded, what was bought is fixed, and a wrong receipt is
 * cancelled and entered again. Only the vendor organization sees it. Reached
 * through its building: BuildingPolicy::viewSupply(), viewSupplyCosts() and
 * manageSupply(). Written by ManageSupplyReceipts.
 *
 * @property int $id
 * @property int $building_id
 * @property int $vendor_organization_id
 * @property int $building_vendor_assignment_id the assignment in force on supply_date
 * @property string $supply_no unique in the building
 * @property string $upstream_supplier_name
 * @property string|null $supplier_reference
 * @property Carbon $supply_date
 * @property string $quantity
 * @property string $measurement_unit
 * @property string $unit_cost
 * @property string $total_cost quantity × unit_cost, rounded to 2 places
 * @property string $currency
 * @property int|null $recorded_by filled in by the database
 * @property string|null $notes
 * @property string $status draft / recorded / verified / cancelled (status_definitions)
 * @property Carbon|null $created_at
 */
class GasSupplyReceipt extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['supply_date' => 'date'];
    }

    /**
     * Those of one vendor, as row-level security shows them (V7.58).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function ofVendor(Builder $query, ?int $organizationId): void
    {
        $query->live()->where('vendor_organization_id', $organizationId);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
