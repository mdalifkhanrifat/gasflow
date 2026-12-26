<?php

namespace App\Actions\Metering;

use App\Models\Buildings\Building;
use App\Models\Metering\Meter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and deletes the meters of a building (meter.manage; V7.54).
 * The database holds the same rules, except that only this class keeps
 * Meter::MEASURING fixed once a meter is in use; the checks here answer with
 * field errors in the user's language.
 */
final class ManageMeters
{
    /**
     * @param  array<string, mixed>  $details  validated by SaveMeterRequest
     */
    public function create(Building $building, array $details): Meter
    {
        $meter = new Meter;
        $meter->forceFill([...$details, 'building_id' => $building->id])->save();

        return $meter;
    }

    /**
     * @param  array<string, mixed>  $details  validated by SaveMeterRequest
     *
     * @throws ValidationException when a meter in use would measure differently
     */
    public function update(Meter $meter, array $details): Meter
    {
        return DB::transaction(function () use ($meter, $details): Meter {
            $locked = $this->lock($meter);
            $locked->forceFill($details);
            $changed = array_keys(array_intersect_key($locked->getDirty(), array_flip(Meter::MEASURING)));
            if ($changed !== [] && $locked->isInUse()) {
                throw ValidationException::withMessages(array_fill_keys($changed, __('metering.meter_measuring_fixed')));
            }
            $locked->save();

            return $this->reload($locked);
        });
    }

    /**
     * @param  'active'|'inactive'|'faulty'  $status
     *
     * @throws ValidationException for a removed or replaced meter, or a fault on a switched-off one
     */
    public function moveTo(Meter $meter, string $status): Meter
    {
        if ($meter->hasEnded()) {
            throw ValidationException::withMessages(['status' => __('metering.meter_ended')]);
        }
        if ($meter->status !== $status && $meter->status !== 'active' && $status !== 'active') {
            throw ValidationException::withMessages(['status' => __('metering.meter_activate_first')]);
        }

        return $this->reload($meter->transitionTo($status));
    }

    /**
     * @throws ValidationException while it has readings or sits somewhere (its last day counts)
     */
    public function delete(Meter $meter): void
    {
        if ($meter->hasReadings()) {
            throw ValidationException::withMessages(['meter' => __('metering.meter_has_readings')]);
        }
        if ($meter->assignments()->live()->whereRaw('(valid_to is null or valid_to >= current_date)')->exists()) {
            throw ValidationException::withMessages(['meter' => __('metering.meter_is_placed')]);
        }

        $meter->delete();
    }

    /**
     * The meter as it is now, held until the transaction ends.
     */
    public function lock(Meter $meter): Meter
    {
        return Meter::query()->live()->lockForUpdate()->findOrFail($meter->id);
    }

    public function reload(Meter $meter): Meter
    {
        return Meter::query()->withPlacement()->findOrFail($meter->id);
    }
}
