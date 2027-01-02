<?php

namespace App\Models\Supply;

use App\Models\Buildings\BuildingVendorAssignment;
use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Another gas in a building from one day on: of another vendor, at another
 * price, or after it ran out (V7.17, V7.66). The readings taken then split
 * the use of the month once it is verified. Recorded by the building's own
 * organization, seen by its vendors too; a wrong one is cancelled and
 * recorded again. Reached through its building: BuildingPolicy::viewSupply(),
 * recordSupplyChanges() and decideSupplyChanges(). Written by
 * ManageSupplyChanges.
 *
 * @property int $id
 * @property int $building_id
 * @property int $vendor_organization_id who supplies since
 * @property int $building_vendor_assignment_id
 * @property int|null $tariff_version_id the rate of that day, when it was known
 * @property Carbon $changed_at
 * @property Carbon $effective_on the first day with the new gas
 * @property string $reason one of REASONS
 * @property string|null $supplier_name the company the gas came from since; empty when it stays the one before (V7.86)
 * @property int|null $recorded_by filled in by the database, as verified_by and verified_at
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property string|null $notes
 * @property string $status recorded / verified / cancelled (status_definitions)
 * @property Carbon|null $created_at
 */
class SupplyChange extends Model
{
    use HasLifecycle;

    public const array REASONS = ['supply_started', 'supply_exhausted', 'vendor_changed', 'price_changed', 'other'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['changed_at' => 'datetime', 'effective_on' => 'date', 'verified_at' => 'datetime'];
    }

    /**
     * With everything SupplyChangeResource shows.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withDetail(Builder $query): void
    {
        $query->live()->with([
            'assignment' => fn (BelongsTo $assignment) => $assignment->withVendor(),
            'readings.meter', 'recorder', 'verifier',
        ]);
    }

    /** @return BelongsTo<BuildingVendorAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(BuildingVendorAssignment::class, 'building_vendor_assignment_id');
    }

    /** @return HasMany<SupplyChangeReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(SupplyChangeReading::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
