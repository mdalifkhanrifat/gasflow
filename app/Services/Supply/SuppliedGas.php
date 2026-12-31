<?php

namespace App\Services\Supply;

use App\Models\Buildings\Building;
use App\Models\Metering\ReadingPeriod;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

/**
 * The gas the request's organization supplied to a building in a reading
 * period: a quantity, never its cost.
 */
final readonly class SuppliedGas
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * Null for whoever may not see receipts, and for an organization that was
     * not the vendor in that period: nobody's gas would read as none.
     *
     * @return array{verified: string, unverified: string}|null recorded receipts by whether they are verified
     */
    public function in(ReadingPeriod $period): ?array
    {
        $building = Building::query()->findOrFail($period->building_id);
        $vendorId = $this->tenant->organization()?->id;
        [$first, $last] = [$period->starts_on->toDateString(), $period->ends_on->toDateString()];
        if ($vendorId === null || Gate::denies('viewSupply', $building)
            || $building->vendorAssignments()->live()->where('vendor_organization_id', $vendorId)->whereIn('status', ['active', 'ended'])
                ->where('valid_from', '<=', $last)->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $first))
                ->doesntExist()) {
            return null;
        }

        $sums = $building->gasSupplyReceipts()->live()->where('vendor_organization_id', $vendorId)
            ->whereBetween('supply_date', [$first, $last])->toBase()
            ->selectRaw("coalesce(sum(quantity) filter (where status = 'verified'), 0) as verified")
            ->selectRaw("coalesce(sum(quantity) filter (where status = 'recorded'), 0) as unverified")
            ->first();

        return ['verified' => (string) ($sums->verified ?? '0'), 'unverified' => (string) ($sums->unverified ?? '0')];
    }
}
