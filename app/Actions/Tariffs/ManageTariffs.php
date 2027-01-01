<?php

namespace App\Actions\Tariffs;

use App\Models\Buildings\Building;
use App\Models\Tariffs\TariffVersion;
use App\Services\Lifecycle\StatusRegistry;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Drafts the gas rates of the request's organization in a building it
 * supplies (tariff.manage), and approves or withdraws them (the permission of
 * that move). The database holds the vendor, overlap and frozen rules too;
 * the one tariff code, and who may approve, only this class.
 *
 * @phpstan-type Rate array{name: string, unit: string, rate: string|int|float, effective_from: string, approval_reference?: string|null}
 */
final class ManageTariffs
{
    private const string ENTITY = 'tariff_versions';

    public function __construct(
        private readonly StatusRegistry $statuses,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  Rate  $details  validated by SaveTariffRequest
     *
     * @throws ValidationException when the organization is not the vendor on the first day
     */
    public function draft(Building $building, array $details): TariffVersion
    {
        return DB::transaction(function () use ($building, $details): TariffVersion {
            // Numbers and the days of approved rates are worked out one writer at a time.
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $tariff = new TariffVersion;
            $tariff->forceFill([
                'building_id' => $building->id,
                'vendor_organization_id' => $this->tenant->organization()?->id,
                'tariff_code' => TariffVersion::CODE,
                'version_no' => (int) $this->versions($building)->max('version_no') + 1,
            ]);

            return $this->save($building, $tariff, $details);
        });
    }

    /**
     * @param  Rate  $details  validated by SaveTariffRequest
     *
     * @throws ValidationException as draft(), and once it is no longer a draft
     */
    public function change(Building $building, TariffVersion $tariff, array $details): TariffVersion
    {
        return DB::transaction(function () use ($building, $tariff, $details): TariffVersion {
            $locked = $this->lock($tariff);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['tariff' => __('tariffs.fixed')]);
            }

            return $this->save($building, $locked, $details);
        });
    }

    /**
     * Approving a rate ends the one before it the day before.
     *
     * @throws ValidationException when it may not move there, the reason is missing, or a later rate is approved
     */
    public function moveTo(Building $building, TariffVersion $tariff, string $status, ?string $reason): TariffVersion
    {
        return DB::transaction(function () use ($building, $tariff, $status, $reason): TariffVersion {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $this->lock($tariff);
            if (! $this->statuses->canTransition(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['status' => __('tariffs.move_refused')]);
            }
            $permission = $this->statuses->permissionFor(self::ENTITY, $locked->status, $status);
            if ($permission !== null) {
                Gate::authorize($permission, $building);
            }
            if ($reason === null && $this->statuses->requiresReason(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['reason' => __('tariffs.reason_needed')]);
            }
            if ($status === 'approved') {
                $this->endTheOneBefore($building, $locked);
            }

            return $locked->transitionTo($status, $reason);
        });
    }

    private function endTheOneBefore(Building $building, TariffVersion $tariff): void
    {
        $from = $tariff->effective_from->toDateString();
        $running = $this->versions($building)->whereIn('status', TariffVersion::PRICING)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->lockForUpdate()->get();
        $later = $running->first(fn (TariffVersion $other): bool => $other->effective_from->toDateString() >= $from);
        if ($later !== null) {
            throw ValidationException::withMessages(['status' => __('tariffs.later_rate', ['day' => $later->effective_from->toDateString()])]);
        }
        foreach ($running as $before) {
            $before->forceFill(['effective_to' => $tariff->effective_from->copy()->subDay()->toDateString()])->save();
        }
    }

    /** @param  Rate  $details */
    private function save(Building $building, TariffVersion $tariff, array $details): TariffVersion
    {
        $day = Carbon::parse($details['effective_from'])->toDateString();
        $assignment = $building->vendorAssignments()->live()->where('assignment_type', 'gas_vendor')
            ->where('vendor_organization_id', $tariff->vendor_organization_id)->whereIn('status', ['active', 'ended'])
            ->where('valid_from', '<=', $day)
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $day))
            ->first();
        if ($assignment === null) {
            throw ValidationException::withMessages(['effective_from' => __('tariffs.not_vendor_then')]);
        }

        $tariff->forceFill([
            'building_vendor_assignment_id' => $assignment->id,
            'name' => $details['name'], 'unit' => $details['unit'], 'rate' => $details['rate'], 'effective_from' => $day,
            'approval_reference' => $details['approval_reference'] ?? null,
        ])->save();

        return $tariff->refresh();
    }

    /** @return Builder<TariffVersion> */
    private function versions(Building $building)
    {
        return $building->tariffVersions()->ofVendor($this->tenant->organization()?->id)
            ->where('tariff_code', TariffVersion::CODE)->getQuery();
    }

    private function lock(TariffVersion $tariff): TariffVersion
    {
        return TariffVersion::query()->live()->lockForUpdate()->findOrFail($tariff->id);
    }
}
