<?php

namespace App\Actions\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\BuildingVendorAssignment;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assigns, ends and cancels the gas vendor of a building (ownership.manage;
 * V7.48). The database holds the same rules (a gas_vendor organization, one
 * vendor at a time, active → ended or cancelled, closed rows fixed); the
 * checks here answer with field errors in the user's language.
 */
final class ManageVendorAssignments
{
    /**
     * The active gas vendors, by name: public id and name only.
     *
     * @return Collection<int, object{public_id: string, name: string}>
     */
    public function directory(): Collection
    {
        /** @var Collection<int, object{public_id: string, name: string}> */
        return $this->activeVendors()->orderBy('name')->get(['public_id', 'name']);
    }

    /**
     * A new vendor from the given day. The current one, begun earlier, ends
     * the day before.
     *
     * @param  array{vendor: string, agreement_reference?: string|null, valid_from: string}  $details  validated by AssignVendorRequest
     *
     * @throws ValidationException for an unknown vendor, another vendor on that day, or gas billed since
     */
    public function assign(Building $building, array $details): BuildingVendorAssignment
    {
        $vendorId = $this->activeVendors()->where('public_id', $details['vendor'])->value('id');
        if ($vendorId === null) {
            throw ValidationException::withMessages(['vendor' => __('buildings.vendor_unknown')]);
        }
        $from = $details['valid_from'];

        return DB::transaction(function () use ($building, $details, $vendorId, $from): BuildingVendorAssignment {
            $this->refuseBilled($building->id, $from, 'valid_from');
            $current = $this->servingFrom($building, $from)->where('status', 'active')->lockForUpdate()->first();
            if ($current !== null && $current->valid_from->toDateString() < $from) {
                $current->forceFill(['valid_to' => Carbon::parse($from)->subDay()->toDateString(), 'status' => 'ended'])->save();
            }
            if ($this->servingFrom($building, $from)->whereIn('status', ['active', 'ended'])->exists()) {
                throw ValidationException::withMessages(['valid_from' => __('buildings.vendor_overlap')]);
            }

            $assignment = new BuildingVendorAssignment;
            $assignment->forceFill([
                'building_id' => $building->id,
                'vendor_organization_id' => (int) $vendorId,
                'agreement_reference' => $details['agreement_reference'] ?? null,
                'valid_from' => $from,
            ])->save();

            return $this->reload($assignment);
        });
    }

    /**
     * @param  'ended'|'cancelled'  $status
     *
     * @throws ValidationException when it is closed already, cancelled while in use, or gas is billed after its last day
     */
    public function close(BuildingVendorAssignment $assignment, string $status, ?string $lastDay): BuildingVendorAssignment
    {
        if ($assignment->status !== 'active') {
            throw ValidationException::withMessages(['status' => __('buildings.vendor_closed')]);
        }
        if ($status === 'cancelled' && $this->inUse($assignment)) {
            throw ValidationException::withMessages(['status' => __('buildings.vendor_in_use')]);
        }
        try {
            DB::transaction(function () use ($assignment, $status, $lastDay): void {
                if ($status === 'ended' && $lastDay !== null) {
                    $this->refuseBilled($assignment->building_id, Carbon::parse($lastDay)->addDay()->toDateString(), 'valid_to');
                }
                $assignment->forceFill(['status' => $status, ...($status === 'ended' ? ['valid_to' => $lastDay] : [])])->save();
            });
        } catch (QueryException $exception) {
            // The vendor's receipts are out of the owner's sight; the database still counts them (V7.58).
            throw $status === 'cancelled' && str_contains($exception->getMessage(), 'gas_supply_receipts')
                ? ValidationException::withMessages(['status' => __('buildings.vendor_in_use')])
                : $exception;
        }

        return $this->reload($assignment);
    }

    /**
     * Gas vendor assignments of the building still in force on or after the day.
     *
     * @return HasMany<BuildingVendorAssignment, Building>
     */
    private function servingFrom(Building $building, string $day)
    {
        return $building->vendorAssignments()->live()->where('assignment_type', 'gas_vendor')
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $day));
    }

    /** Who supplies stays as it is on the days a vendor has billed (V7.66). */
    private function refuseBilled(int $buildingId, string $from, string $field): void
    {
        DB::select('select lock_billing_timeline(?)', [$buildingId]);
        $billed = DB::selectOne('select ends_on from vendor_billed_days(?, ?, null)', [$buildingId, $from]);
        if ($billed !== null) {
            throw ValidationException::withMessages([$field => __('buildings.vendor_days_billed', ['day' => $billed->ends_on])]);
        }
    }

    private function activeVendors(): Builder
    {
        return DB::table(DB::raw('gas_vendor_directory() as vendor'))->where('is_active', true);
    }

    private function inUse(BuildingVendorAssignment $assignment): bool
    {
        foreach (['tariff_versions', 'gas_supply_receipts', 'supply_changes', 'invoices'] as $table) {
            if (DB::table($table)->where('building_vendor_assignment_id', $assignment->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function reload(BuildingVendorAssignment $assignment): BuildingVendorAssignment
    {
        return BuildingVendorAssignment::query()->withVendor()->findOrFail($assignment->id);
    }
}
