<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The gas vendor of a building for a time (design 01 §4.1, V7.48): one at a
 * time. Active, then ended or cancelled for good; its vendor never changes,
 * its dates only while active. A change of vendor ends this one and adds a
 * new one; the rows are history and never deleted. Reached only through its
 * building: BuildingPolicy::viewOwnership() and manageOwnership().
 *
 * @property int $id
 * @property int $building_id
 * @property int $vendor_organization_id a gas_vendor organization
 * @property string $assignment_type gas_vendor
 * @property string|null $agreement_reference
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to the last day; null: open-ended
 * @property string $status active / ended / cancelled (status_definitions)
 * @property Carbon|null $created_at
 * @property string|null $vendor_public_id with withVendor()
 * @property string|null $vendor_name with withVendor()
 */
class BuildingVendorAssignment extends Model
{
    use HasLifecycle;

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date'];
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /**
     * With the vendor's public id and name, which row-level security does
     * not show otherwise (gas_vendor_directory(), V7.48).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withVendor(Builder $query): void
    {
        $query->leftJoin(DB::raw('gas_vendor_directory() as vendor'), 'vendor.id', '=', 'building_vendor_assignments.vendor_organization_id')
            ->select('building_vendor_assignments.*', 'vendor.public_id as vendor_public_id', 'vendor.name as vendor_name');
    }
}
