<?php

namespace App\Actions\Metering;

use App\Models\Buildings\Building;
use App\Models\Buildings\Flat;
use App\Models\Metering\Meter;
use App\Models\Metering\MeterAssignment;
use App\Models\Metering\MeterEvent;
use App\Models\Metering\MeterHandover;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Places a meter, takes it out of its place, removes it for good or puts
 * another in its place (meter.manage; V7.54). Each is one transaction and
 * records its event before the status, as a removed or replaced meter gets
 * no new event; the occupant billed there is closed with the same reading.
 * The database holds the same rules (one place per meter, one
 * meter per flat, first and last day once); the checks here answer with
 * field errors in the user's language.
 */
final class PlaceMeters
{
    public function __construct(private readonly ManageMeters $meters, private readonly HandOverMeters $handovers) {}

    /**
     * @param  array{flat_id?: int|null, valid_from: string, opening_reading: int|float|string}  $details  validated by PlaceMeterRequest
     *
     * @throws ValidationException for a meter not in use, an unknown flat, or days already taken
     */
    public function place(Building $building, Meter $meter, array $details): MeterAssignment
    {
        return DB::transaction(function () use ($building, $meter, $details): MeterAssignment {
            $locked = $this->lockCurrent($meter);
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['meter' => __('metering.meter_activate_first')]);
            }
            $flatId = $details['flat_id'] ?? null;
            if ($flatId !== null) {
                $this->lockFreeFlat($building, (int) $flatId, $details['valid_from']);
            }
            if ($locked->assignments()->whereRaw("coalesce(valid_to, 'infinity') >= ?", [$details['valid_from']])->exists()) {
                throw ValidationException::withMessages(['valid_from' => __('metering.meter_placed_then')]);
            }

            return $this->install($building, $locked, $flatId === null ? null : (int) $flatId, $details['valid_from'], $details['opening_reading']);
        });
    }

    /**
     * Takes a meter out of its place; it can be placed again.
     *
     * @param  array{valid_to: string, closing_reading?: int|float|string|null, reason?: string|null}  $details  validated by EndMeterAssignmentRequest
     *
     * @throws ValidationException when it ended already, or the reading does not fit
     */
    public function end(Meter $meter, MeterAssignment $assignment, array $details): MeterAssignment
    {
        return DB::transaction(function () use ($meter, $assignment, $details): MeterAssignment {
            $locked = $this->meters->lock($meter);
            $current = $locked->assignments()->live()->findOrFail($assignment->id);
            if ($current->valid_to !== null) {
                throw ValidationException::withMessages(['valid_to' => __('metering.placement_ended')]);
            }
            $this->close($locked, $current, $details['valid_to'], 'valid_to', $details['closing_reading'] ?? null, $details['reason'] ?? null);

            return $current->refresh()->load('flat');
        });
    }

    /**
     * Removes a meter for good; its place ends on that day.
     *
     * @param  array{removed_on: string, closing_reading?: int|float|string|null, reason?: string|null}  $details  validated by RemoveMeterRequest
     *
     * @throws ValidationException when it is gone already, or the day or reading does not fit
     */
    public function remove(Building $building, Meter $meter, array $details): Meter
    {
        return DB::transaction(function () use ($building, $meter, $details): Meter {
            $locked = $this->lockCurrent($meter);
            $reading = $details['closing_reading'] ?? null;
            $reason = $details['reason'] ?? null;
            $placement = $this->currentPlacement($locked);
            if ($placement !== null) {
                $this->close($locked, $placement, $details['removed_on'], 'removed_on', $reading, $reason);
            } elseif ($locked->assignments()->where('valid_to', '>', $details['removed_on'])->exists()) {
                throw ValidationException::withMessages(['removed_on' => __('metering.meter_placed_then')]);
            }
            $this->record($building, $locked, 'removed', $details['removed_on'], $reading, $reason);

            return $this->meters->reload($locked->transitionTo('removed', $reason));
        });
    }

    /**
     * Puts a new meter of the same type in the place of this one from the
     * given day; the old one's last day is the day before, as a flat has one
     * meter a day. The occupant billed for the old one is billed for the new.
     *
     * @param  array{replaced_on: string, closing_reading?: int|float|string|null, reason?: string|null, meter: array<string, mixed>}  $details  validated by ReplaceMeterRequest
     * @return Meter the new meter
     *
     * @throws ValidationException when it sits nowhere, its type is switched off, or the day or reading does not fit
     */
    public function replace(Building $building, Meter $meter, array $details): Meter
    {
        return DB::transaction(function () use ($building, $meter, $details): Meter {
            $locked = $this->lockCurrent($meter);
            $placement = $this->currentPlacement($locked)
                ?? throw ValidationException::withMessages(['meter' => __('metering.meter_not_placed')]);
            if (! DB::table('meter_type_catalog')->where('code', $locked->meter_type)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['meter' => __('metering.meter_type_inactive')]);
            }
            $reading = $details['closing_reading'] ?? null;
            $reason = $details['reason'] ?? null;
            $lastDay = Date::parse($details['replaced_on'])->subDay()->toDateString();

            $handover = $this->close($locked, $placement, $lastDay, 'replaced_on', $reading, $reason);
            $this->record($building, $locked, 'replaced', $details['replaced_on'], $reading, $reason);
            $locked->transitionTo('replaced', $reason);

            $new = $this->meters->create($building, [...$details['meter'], 'meter_type' => $locked->meter_type]);
            $newPlacement = $this->install($building, $new, $placement->flat_id, $details['replaced_on'], $new->initial_reading);
            if ($handover !== null) {
                $this->handovers->carryOver($handover, $newPlacement, $details['replaced_on'], $new->initial_reading);
            }

            return $this->meters->reload($new);
        });
    }

    /**
     * @throws ValidationException for a removed or replaced meter
     */
    private function lockCurrent(Meter $meter): Meter
    {
        $locked = $this->meters->lock($meter);
        if ($locked->hasEnded()) {
            throw ValidationException::withMessages(['meter' => __('metering.meter_ended')]);
        }

        return $locked;
    }

    private function currentPlacement(Meter $meter): ?MeterAssignment
    {
        return $meter->assignments()->live()->whereNull('valid_to')->first();
    }

    /**
     * Holds the flat, so two meters are not placed in it at once.
     *
     * @throws ValidationException for a flat not of this building, or one with a meter from that day on
     */
    private function lockFreeFlat(Building $building, int $flatId, string $from): void
    {
        if ($building->flats()->live()->whereKey($flatId)->lockForUpdate()->first() === null) {
            throw ValidationException::withMessages(['flat_id' => __('metering.flat_unknown')]);
        }
        if (MeterAssignment::query()->where('flat_id', $flatId)->whereRaw("coalesce(valid_to, 'infinity') >= ?", [$from])->exists()) {
            throw ValidationException::withMessages(['flat_id' => __('metering.flat_has_meter')]);
        }
    }

    private function install(Building $building, Meter $meter, ?int $flatId, string $day, int|float|string $reading): MeterAssignment
    {
        $assignment = new MeterAssignment;
        $assignment->forceFill([
            'building_id' => $building->id, 'meter_id' => $meter->id, 'flat_id' => $flatId,
            'valid_from' => $day, 'opening_reading' => $reading,
        ])->save();
        $this->record($building, $meter, 'installed', $day, $reading, null);
        if ($meter->installed_at === null) {
            $meter->forceFill(['installed_at' => $day])->save();
        }

        return $assignment->load('flat');
    }

    /**
     * Writes the last day and closing reading, once. A reading below the
     * opening one is only possible on a meter that rolls over; none at all
     * only on a faulty one, with a reason. The open handover ends first, on
     * the same day.
     *
     * @param  string  $dayField  the field the caller named the day by
     * @return MeterHandover|null the handover it ended
     *
     * @throws ValidationException when the day or reading does not fit
     */
    private function close(Meter $meter, MeterAssignment $placement, string $lastDay, string $dayField, int|float|string|null $reading, ?string $reason): ?MeterHandover
    {
        if ($lastDay < $placement->valid_from->toDateString()) {
            throw ValidationException::withMessages([$dayField => __('metering.placement_day_too_early', ['day' => $placement->valid_from->toDateString()])]);
        }
        if ($reading !== null && $meter->rollover_max === null && (float) $reading < (float) $placement->opening_reading) {
            throw ValidationException::withMessages(['closing_reading' => __('metering.reading_below_opening', ['reading' => (string) (float) $placement->opening_reading])]);
        }
        $handover = $this->handovers->closeIn($meter, $placement, $lastDay, $dayField, $reading, $reason);
        $placement->forceFill(['valid_to' => $lastDay, 'closing_reading' => $reading, 'note' => $reason ?? $placement->note])->save();

        return $handover;
    }

    /**
     * An event of a day: written as its start in the building's timezone,
     * in the application's (timestamps are written without their offset).
     */
    private function record(Building $building, Meter $meter, string $type, string $day, int|float|string|null $reading, ?string $reason): void
    {
        (new MeterEvent)->forceFill([
            'meter_id' => $meter->id, 'event_type' => $type,
            'event_at' => Date::parse($day, $building->timezone)->setTimezone(config()->string('app.timezone')),
            'reading_at_event' => $reading, 'reason' => $reason,
        ])->save();
    }
}
