<?php

namespace App\Actions\Buildings;

use App\Actions\Metering\HandOverMeters;
use App\Models\Buildings\Flat;
use App\Models\Buildings\FlatOccupancy;
use App\Models\Customers\Customer;
use App\Models\Metering\MeterHandover;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Places, ends and cancels who lives in a flat (occupancy.manage; V7.49).
 * The database holds the same rules (own customer, one primary contact at a
 * time, last day once, nothing under a deleted flat or customer); the
 * checks here answer with field errors in the user's language.
 */
final class ManageOccupancies
{
    public function __construct(private readonly TenantContext $tenant, private readonly HandOverMeters $handovers) {}

    /**
     * @param  array{customer: string, occupancy_type: string, valid_from: string, valid_to?: string|null, is_primary_contact?: bool}  $details  validated by PlaceOccupancyRequest
     *
     * @throws ValidationException for a customer not of this organization, or a second primary contact
     */
    public function place(Flat $flat, array $details): FlatOccupancy
    {
        $customerId = Customer::query()->live()->where('public_id', $details['customer'])
            ->where('tenant_organization_id', $this->tenant->organization()?->id)->value('id');
        if ($customerId === null) {
            throw ValidationException::withMessages(['customer' => __('buildings.occupancy_customer_unknown')]);
        }
        $primary = (bool) ($details['is_primary_contact'] ?? false);
        $until = $details['valid_to'] ?? null;

        return DB::transaction(function () use ($flat, $details, $customerId, $primary, $until): FlatOccupancy {
            if ($primary && $this->primaryContactsDuring($flat, $details['valid_from'], $until)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['is_primary_contact' => __('buildings.occupancy_primary_overlap')]);
            }

            $occupancy = new FlatOccupancy;
            $occupancy->forceFill([
                'flat_id' => $flat->id,
                'customer_id' => (int) $customerId,
                'occupancy_type' => $details['occupancy_type'],
                'valid_from' => $details['valid_from'],
                'valid_to' => $until,
                'is_primary_contact' => $primary,
            ])->save();

            return $this->reload($occupancy);
        });
    }

    /**
     * Ended keeps a last day already written; cancelled (never lived there)
     * also gives up the primary contact, so its days are free again. A meter
     * billed to it is closed on its last day with that reading.
     *
     * @param  'ended'|'cancelled'  $status
     *
     * @throws ValidationException when it is closed already, ended on another day than its last one, or a meter billed to it does not fit
     */
    public function close(FlatOccupancy $occupancy, string $status, ?string $lastDay, int|float|string|null $closingReading = null, ?string $reason = null): FlatOccupancy
    {
        return DB::transaction(function () use ($occupancy, $status, $lastDay, $closingReading, $reason): FlatOccupancy {
            $handover = $this->handovers->lockOpenOf($occupancy);
            $locked = FlatOccupancy::query()->live()->lockForUpdate()->findOrFail($occupancy->id);
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['status' => __('buildings.occupancy_closed')]);
            }
            $written = $locked->valid_to?->toDateString();
            if ($status === 'ended' && $written !== null && $lastDay !== null && $lastDay !== $written) {
                throw ValidationException::withMessages(['valid_to' => __('buildings.occupancy_end_fixed', ['day' => $written])]);
            }
            if ($status === 'cancelled' && $locked->handovers()->standing()->exists()) {
                throw ValidationException::withMessages(['status' => __('buildings.occupancy_has_meter')]);
            }
            if ($status === 'ended') {
                $this->closeMeter($locked, $handover, (string) ($written ?? $lastDay), $closingReading, $reason);
            }
            $locked->forceFill(['status' => $status, ...match ($status) {
                'ended' => ['valid_to' => $written ?? $lastDay],
                'cancelled' => ['is_primary_contact' => false],
            }])->save();

            return $this->reload($locked);
        });
    }

    /**
     * The days nobody (no occupancy that was not cancelled) is placed in the
     * flat, from its first occupancy on; the last gap stays open.
     *
     * @return list<array{from: string, to: string|null}>
     */
    public function vacancies(Flat $flat): array
    {
        $gaps = [];
        $lastCovered = null;
        foreach ($flat->occupancies()->live()->where('status', '<>', 'cancelled')->orderBy('valid_from')->get(['valid_from', 'valid_to']) as $row) {
            if ($lastCovered !== null && $row->valid_from->greaterThan($lastCovered->copy()->addDay())) {
                $gaps[] = ['from' => $lastCovered->copy()->addDay()->toDateString(), 'to' => $row->valid_from->copy()->subDay()->toDateString()];
            }
            // An open-ended occupancy covers every later day.
            if ($row->valid_to === null) {
                return $gaps;
            }
            $lastCovered = $lastCovered === null || $row->valid_to->greaterThan($lastCovered) ? $row->valid_to : $lastCovered;
        }
        if ($lastCovered !== null) {
            $gaps[] = ['from' => $lastCovered->copy()->addDay()->toDateString(), 'to' => null];
        }

        return $gaps;
    }

    /**
     * @throws ValidationException when a meter was billed to it after its last day, or the last reading does not fit
     */
    private function closeMeter(FlatOccupancy $occupancy, ?MeterHandover $handover, string $lastDay, int|float|string|null $reading, ?string $reason): void
    {
        $later = $occupancy->handovers()->standing()->where('valid_to', '>', $lastDay)->max('valid_to');
        if ($later !== null) {
            throw ValidationException::withMessages(['valid_to' => __('metering.handover_ends_later', ['day' => $later])]);
        }
        if ($handover === null) {
            return;
        }
        // A reading of a day still to come cannot have been taken.
        if ($lastDay > now($occupancy->flat?->building?->timezone)->toDateString()) {
            throw ValidationException::withMessages(['valid_to' => __('buildings.occupancy_meter_future')]);
        }
        $meter = $handover->placement?->meter;
        if ($meter !== null) {
            $this->handovers->close($meter, $handover, $lastDay, 'valid_to', $reading, $reason);
        }
    }

    /**
     * @return HasMany<FlatOccupancy, Flat>
     */
    private function primaryContactsDuring(Flat $flat, string $from, ?string $until)
    {
        return $flat->occupancies()->where('is_primary_contact', true)
            ->where('valid_from', '<=', $until ?? '9999-12-31')
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $from));
    }

    private function reload(FlatOccupancy $occupancy): FlatOccupancy
    {
        return FlatOccupancy::query()->withCustomer()->with('openHandover.placement.meter')->findOrFail($occupancy->id);
    }
}
