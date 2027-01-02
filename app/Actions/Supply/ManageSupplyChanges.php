<?php

namespace App\Actions\Supply;

use App\Actions\Buildings\ManageVendorAssignments;
use App\Actions\Tenancy\ManageBuildingAccess;
use App\Models\Buildings\Building;
use App\Models\Buildings\BuildingVendorAssignment;
use App\Models\Metering\Meter;
use App\Models\Supply\SupplyChange;
use App\Models\Supply\SupplyChangeReading;
use App\Models\Tariffs\TariffVersion;
use App\Models\Tenancy\BuildingAccessGrant;
use App\Services\Lifecycle\StatusRegistry;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Records that a building gets other gas from a day on, and verifies or
 * cancels it (design V7.66; owner, 2027-01-01). With another vendor the
 * vendor is assigned and let into the building in the same transaction; it
 * sets its own rate afterwards. Cancelling a change leaves the vendor in
 * place. PostgreSQL holds the same rules; the checks here answer with field
 * errors. Who verifies and cancels, and the reason, only this class checks.
 *
 * @phpstan-type Change array{effective_on: string, reason: string, supplier_name?: string|null, vendor?: string|null, agreement_reference?: string|null, notes?: string|null, readings: list<array{meter_id: int, reading: int|float|string}>}
 */
final class ManageSupplyChanges
{
    private const string ENTITY = 'supply_changes';

    public function __construct(
        private readonly ManageVendorAssignments $vendors,
        private readonly ManageBuildingAccess $access,
        private readonly StatusRegistry $statuses,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  Change  $details  validated by RecordSupplyChangeRequest
     *
     * @throws ValidationException when the days are billed, the day has a change, nobody supplies, or a reading does not fit
     */
    public function record(Building $building, array $details): SupplyChange
    {
        return DB::transaction(function () use ($building, $details): SupplyChange {
            $day = $details['effective_on'];
            $vendor = $details['vendor'] ?? null;
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $this->refuseBilled($building, $day, 'effective_on');
            if ($building->supplyChanges()->live()->where('effective_on', $day)->where('status', '<>', 'cancelled')->exists()) {
                $this->refuse('effective_on', 'change_exists');
            }
            if ($vendor !== null) {
                $this->bringIn($building, $vendor, $day, $details['agreement_reference'] ?? null);
            }
            $assignment = $this->servingOn($building, $day) ?? $this->refuse('effective_on', 'no_vendor_then');
            $meters = $this->metersOf($building, $day, $details['readings']);

            // By the clock of the database, which refuses a later time than the start of this transaction.
            $now = Carbon::parse((string) DB::scalar('select now()'));
            $change = new SupplyChange;
            $change->forceFill([
                'building_id' => $building->id, 'vendor_organization_id' => $assignment->vendor_organization_id,
                'building_vendor_assignment_id' => $assignment->id, 'tariff_version_id' => $this->rateOn($building, $day),
                'changed_at' => Carbon::parse($day, $building->timezone)->min($now), 'effective_on' => $day,
                'reason' => $details['reason'], 'supplier_name' => $details['supplier_name'] ?? null, 'notes' => $details['notes'] ?? null,
            ])->save();
            foreach ($details['readings'] as $index => $taken) {
                (new SupplyChangeReading)->forceFill([
                    'supply_change_id' => $change->id, 'building_id' => $building->id, 'meter_id' => $meters[$index]->id, 'reading' => $taken['reading'],
                ])->save();
            }

            return $this->reload($change);
        });
    }

    /**
     * @throws ValidationException when it may not move there, the reason is missing, the days are billed, or it does not fit any more
     */
    public function moveTo(Building $building, SupplyChange $change, string $status, ?string $reason): SupplyChange
    {
        return DB::transaction(function () use ($building, $change, $status, $reason): SupplyChange {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $building->supplyChanges()->live()->lockForUpdate()->findOrFail($change->id);
            if (! $this->statuses->canTransition(self::ENTITY, $locked->status, $status)) {
                $this->refuse('status', 'change_move_refused');
            }
            $permission = $this->statuses->permissionFor(self::ENTITY, $locked->status, $status);
            if ($permission !== null) {
                Gate::authorize($permission, $building);
            }
            if ($reason === null && $this->statuses->requiresReason(self::ENTITY, $locked->status, $status)) {
                $this->refuse('reason', 'receipt_reason_needed');
            }
            $day = $locked->effective_on->toDateString();
            // One that never counted may go at any time.
            if ($status === 'verified' || $locked->status === 'verified') {
                $this->refuseBilled($building, $day, 'status');
            }
            if ($status === 'verified') {
                $this->refuseOutdated($building, $locked, $day);
            }
            $locked->transitionTo($status, $reason);

            return $this->reload($locked);
        });
    }

    /** Assigns the vendor from the day, and lets it into the building unless it is there. */
    private function bringIn(Building $building, string $vendor, string $day, ?string $agreement): void
    {
        $owner = $this->tenant->organization() ?? throw new AuthorizationException;
        Gate::authorize('manageOwnership', $building);
        $before = $this->servingOn($building, $day);
        try {
            $assignment = $this->vendors->assign($building, ['vendor' => $vendor, 'agreement_reference' => $agreement, 'valid_from' => $day]);
        } catch (ValidationException $refused) {
            throw ValidationException::withMessages(Arr::mapWithKeys($refused->errors(),
                fn (array $messages, string $field): array => [$field === 'valid_from' ? 'effective_on' : $field => $messages]));
        }
        if ($assignment->vendor_organization_id === $before?->vendor_organization_id) {
            $this->refuse('vendor', 'vendor_same');
        }

        $from = min($day, now($building->timezone)->toDateString());
        $inside = $assignment->vendor_organization_id === $owner->id || BuildingAccessGrant::query()->live()
            ->where('building_id', $building->id)->where('grantee_organization_id', $assignment->vendor_organization_id)
            ->where('access_role', 'gas_vendor')->whereIn('status', ['pending', 'active'])
            ->where(fn ($grants) => $grants->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->exists();
        if (! $inside) {
            Gate::authorize('create', BuildingAccessGrant::class);
            $this->access->grant($owner, $building->public_id, $vendor, 'gas_vendor', $from, null);
        }
    }

    private function servingOn(Building $building, string $day): ?BuildingVendorAssignment
    {
        return $building->vendorAssignments()->live()->where('assignment_type', 'gas_vendor')->whereIn('status', ['active', 'ended'])
            ->where('valid_from', '<=', $day)
            ->where(fn ($days) => $days->whereNull('valid_to')->orWhere('valid_to', '>=', $day))->first();
    }

    /** The approved rate of that day; a new vendor sets its own later. */
    private function rateOn(Building $building, string $day): ?int
    {
        $id = DB::scalar('select tariff_version_id from tariff_rate_segments(?, ?, null, ?, ?)', [$building->id, TariffVersion::CODE, $day, $day]);

        return is_int($id) ? $id : null;
    }

    /**
     * The meter of each reading: in the building, in its place that day, and
     * with the building's main meter among them.
     *
     * @param  list<array{meter_id: int, reading: int|float|string}>  $readings
     * @return list<Meter>
     *
     * @throws ValidationException
     */
    private function metersOf(Building $building, string $day, array $readings): array
    {
        $found = $building->meters()->live()->whereIn('id', array_column($readings, 'meter_id'))->get()->keyBy('id');
        $meters = [];
        $errors = [];
        foreach ($readings as $index => $taken) {
            $meter = $found->get($taken['meter_id']);
            if ($meter === null || ($meter->meter_type !== 'main' && $meter->placementOn($day) === null)) {
                $errors["readings.{$index}.meter_id"] = __('supply.meter_not_there');
            } elseif (($odd = $meter->misfit($day, (string) $taken['reading'])) !== null) {
                $errors["readings.{$index}.reading"] = $odd;
            } else {
                $meters[] = $meter;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if (! $found->contains('meter_type', 'main')) {
            $this->refuse('readings', 'main_meter_needed');
        }

        return $meters;
    }

    /** What was written since it was recorded can contradict it. */
    private function refuseOutdated(Building $building, SupplyChange $change, string $day): void
    {
        if ($this->servingOn($building, $day)?->id !== $change->building_vendor_assignment_id) {
            $this->refuse('status', 'change_vendor_gone');
        }
        foreach ($change->readings()->with('meter')->get() as $taken) {
            $odd = $taken->meter->misfit($day, $taken->reading);
            if ($odd !== null) {
                throw ValidationException::withMessages(['status' => "{$taken->meter->meter_number}: {$odd}"]);
            }
        }
    }

    private function refuseBilled(Building $building, string $day, string $field): void
    {
        $billed = DB::selectOne('select ends_on from vendor_billed_days(?, ?, ?)', [$building->id, $day, $day]);
        if ($billed !== null) {
            $this->refuse($field, 'days_billed', ['day' => $billed->ends_on]);
        }
    }

    /** @param  array<string, string>  $values */
    private function refuse(string $field, string $message, array $values = []): never
    {
        throw ValidationException::withMessages([$field => __("supply.{$message}", $values)]);
    }

    private function reload(SupplyChange $change): SupplyChange
    {
        return SupplyChange::query()->withDetail()->findOrFail($change->id);
    }
}
