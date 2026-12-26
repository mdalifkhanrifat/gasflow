<?php

namespace App\Actions\Metering;

use App\Models\Buildings\FlatOccupancy;
use App\Models\Metering\Meter;
use App\Models\Metering\MeterAssignment;
use App\Models\Metering\MeterHandover;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hands a placed meter from one occupant to the next, ends that when the
 * occupant or the meter leaves, and cancels a wrong one (meter.manage;
 * V7.55). The database keeps a handover inside its occupancy and placement,
 * so whoever ends one of those ends the handover first, in the same
 * transaction, with closeIn() or close(). That readings follow on from each
 * other is checked only here. The meter is always locked before the occupancy.
 */
final class HandOverMeters
{
    public function __construct(private readonly ManageMeters $meters) {}

    /**
     * Bills the meter to an occupancy from that day. One reading serves
     * both: it closes the occupant before, on the day before, and opens the
     * new one. For an occupant who left or a meter that was taken out (a
     * cancelled handover written again), it ends at once, with a last reading.
     *
     * @param  array{occupancy_id: int, handed_over_on: string, reading: int|float|string, closing_reading?: int|float|string|null, note?: string|null}  $details  validated by HandOverMeterRequest
     *
     * @throws ValidationException when the meter is in no flat, or the occupancy, day or reading does not fit
     */
    public function handOver(Meter $meter, array $details): MeterHandover
    {
        return DB::transaction(function () use ($meter, $details): MeterHandover {
            $locked = $this->meters->lock($meter);
            $placement = $this->placementOn($locked, $details['handed_over_on'])
                ?? throw ValidationException::withMessages(['meter' => __('metering.handover_needs_flat')]);
            $occupancy = FlatOccupancy::query()->live()->where('flat_id', $placement->flat_id)->whereIn('status', ['active', 'ended'])
                ->whereIn('occupancy_type', MeterHandover::BILLED_TYPES)->lockForUpdate()->find($details['occupancy_id'])
                ?? throw ValidationException::withMessages(['occupancy_id' => __('metering.handover_occupancy_unknown')]);
            $day = Date::parse($details['handed_over_on']);

            if ($day->lessThan($placement->valid_from)) {
                throw ValidationException::withMessages(['handed_over_on' => __('metering.handover_before_placement', ['day' => $placement->valid_from->toDateString()])]);
            }
            if ($day->lessThan($occupancy->valid_from) || ($occupancy->valid_to !== null && $day->greaterThan($occupancy->valid_to))) {
                throw ValidationException::withMessages(['handed_over_on' => __('metering.handover_outside_occupancy')]);
            }

            $previous = $placement->handovers()->standing()->orderByDesc('valid_from')->first();
            if ($previous !== null && $previous->valid_to === null) {
                if ($previous->flat_occupancy_id === $occupancy->id) {
                    throw ValidationException::withMessages(['occupancy_id' => __('metering.handover_same_occupancy')]);
                }
                $this->close($locked, $previous, $day->copy()->subDay()->toDateString(), 'handed_over_on', $details['reading'], null, 'reading');
            } elseif ($previous?->valid_to !== null) {
                $this->followOn($locked, $previous->valid_to, $previous->closing_reading, $day, $details['reading']);
            } else {
                $this->followOn($locked, $placement->valid_from->copy()->subDay(), $placement->opening_reading, $day, $details['reading']);
            }

            return $this->start($placement, $occupancy->id, $details['handed_over_on'], $details['reading'], $details['note'] ?? null,
                $this->endOf($locked, $placement, $occupancy, $details));
        });
    }

    /**
     * The open handover of an occupancy, its meter locked, or null.
     */
    public function lockOpenOf(FlatOccupancy $occupancy): ?MeterHandover
    {
        $meter = $occupancy->openHandover()->first()?->placement?->meter;
        if ($meter !== null) {
            $this->meters->lock($meter);
        }

        return $meter === null ? null : $occupancy->openHandover()->first();
    }

    /**
     * Ends the open handover of a placement that ends on that day.
     *
     * @return MeterHandover|null the one it ended
     *
     * @throws ValidationException when an occupant was billed after that day, or the day or reading does not fit
     */
    public function closeIn(Meter $meter, MeterAssignment $placement, string $lastDay, string $dayField, int|float|string|null $reading, ?string $reason): ?MeterHandover
    {
        $latest = $placement->handovers()->standing()->orderByDesc('valid_from')->first();
        if ($latest?->valid_to !== null && $latest->valid_to->toDateString() > $lastDay) {
            throw ValidationException::withMessages([$dayField => __('metering.handover_ends_later', ['day' => $latest->valid_to->toDateString()])]);
        }
        if ($latest === null || $latest->valid_to !== null) {
            return null;
        }
        $this->close($meter, $latest, $lastDay, $dayField, $reading, $reason);

        return $latest;
    }

    /**
     * Writes the last day and closing reading, once. A reading below the
     * opening one is only possible on a meter that rolls over; that none at
     * all needs a faulty meter and a reason is the request's to check.
     *
     * @param  string  $dayField  the field the caller named the day by, as $readingField for the reading
     *
     * @throws ValidationException when the day or reading does not fit
     */
    public function close(Meter $meter, MeterHandover $handover, string $lastDay, string $dayField, int|float|string|null $reading, ?string $reason, string $readingField = 'closing_reading'): void
    {
        if ($lastDay < $handover->valid_from->toDateString()) {
            throw ValidationException::withMessages([$dayField => __('metering.handover_day_too_early', ['day' => $handover->valid_from->toDateString()])]);
        }
        $leaves = $handover->occupancy?->valid_to?->toDateString();
        if ($leaves !== null && $lastDay > $leaves) {
            throw ValidationException::withMessages([$dayField => __('metering.handover_occupant_left', ['day' => $leaves])]);
        }
        if ($reading !== null) {
            $this->refuseBelow($meter, $handover->opening_reading, $reading, $readingField);
        }
        $handover->forceFill(['valid_to' => $lastDay, 'closing_reading' => $reading, 'handover_note' => $reason ?? $handover->handover_note])->save();
    }

    /**
     * Bills the meter that took the place of another to the same occupant,
     * unless the day before was their last.
     */
    public function carryOver(MeterHandover $ended, MeterAssignment $placement, string $day, int|float|string $reading): void
    {
        $leaves = $ended->occupancy?->valid_to?->toDateString();
        if ($leaves === null || $day <= $leaves) {
            $this->start($placement, $ended->flat_occupancy_id, $day, $reading, null);
        }
    }

    /**
     * Cancels a handover entered by mistake; its days are free again. The
     * latest of its placement first, so no days are left out between two.
     *
     * @throws ValidationException when it is cancelled already, not the latest, or in use
     */
    public function cancel(Meter $meter, MeterHandover $handover, string $reason): MeterHandover
    {
        return DB::transaction(function () use ($meter, $handover, $reason): MeterHandover {
            $this->meters->lock($meter);
            $current = MeterHandover::query()->live()->findOrFail($handover->id);
            $refusal = match (true) {
                $current->status !== 'active' => 'metering.handover_cancelled',
                MeterHandover::query()->standing()->where('meter_assignment_id', $current->meter_assignment_id)
                    ->where('valid_from', '>', $current->valid_from)->exists() => 'metering.handover_not_latest',
                $current->isInUse() => 'metering.handover_in_use',
                default => null,
            };
            if ($refusal !== null) {
                throw ValidationException::withMessages(['handover' => __($refusal)]);
            }

            return $this->reload($current->transitionTo('cancelled', $reason));
        });
    }

    /**
     * The place in a flat the meter had on that day, or has now.
     */
    private function placementOn(Meter $meter, string $day): ?MeterAssignment
    {
        $placements = $meter->assignments()->live()->whereNotNull('flat_id')->orderByDesc('valid_from')->get();

        return $placements->first(fn (MeterAssignment $placement): bool => $placement->valid_from->toDateString() <= $day
                && ($placement->valid_to === null || $placement->valid_to->toDateString() >= $day))
            ?? $placements->firstWhere('valid_to', null);
    }

    /**
     * The last day and closing reading of a handover that is over when it is
     * written, or nothing while both occupant and meter are still there.
     *
     * @param  array{reading: int|float|string, closing_reading?: int|float|string|null, note?: string|null, ...}  $details
     * @return array{valid_to?: string, closing_reading?: int|float|string|null}
     *
     * @throws ValidationException when the closing reading is missing, not due, or does not fit
     */
    private function endOf(Meter $meter, MeterAssignment $placement, FlatOccupancy $occupancy, array $details): array
    {
        $closing = $details['closing_reading'] ?? null;
        $placed = $placement->valid_to?->toDateString();
        $lived = $occupancy->status === 'ended' ? $occupancy->valid_to?->toDateString() : null;
        $days = array_filter([$placed, $lived]);
        if ($days === []) {
            return $closing === null ? [] : throw ValidationException::withMessages(['closing_reading' => __('metering.handover_not_over')]);
        }
        $lastDay = min($days);
        // A reading of a day still to come cannot have been taken.
        if ($lastDay > now($meter->building?->timezone)->toDateString()) {
            throw ValidationException::withMessages(['occupancy_id' => __('buildings.occupancy_meter_future')]);
        }
        $withPlacement = $lastDay === $placed;
        if ($closing === null) {
            $unread = ($withPlacement && $placement->closing_reading === null) || ($meter->status === 'faulty' && ($details['note'] ?? null) !== null);

            return $unread ? ['valid_to' => $lastDay] : throw ValidationException::withMessages(['closing_reading' => __('metering.handover_closing_needed', ['day' => $lastDay])]);
        }
        if ($withPlacement && $placement->closing_reading !== null && (float) $closing !== (float) $placement->closing_reading) {
            throw ValidationException::withMessages(['closing_reading' => __('metering.handover_closing_differs', ['reading' => (string) (float) $placement->closing_reading])]);
        }
        $this->refuseBelow($meter, $details['reading'], $closing, 'closing_reading');

        return ['valid_to' => $lastDay, 'closing_reading' => $closing];
    }

    /**
     * @throws ValidationException for a reading below the opening one, unless the meter rolls over
     */
    private function refuseBelow(Meter $meter, int|float|string $opening, int|float|string $reading, string $field): void
    {
        if ($meter->rollover_max === null && (float) $reading < (float) $opening) {
            throw ValidationException::withMessages([$field => __('metering.reading_below_opening', ['reading' => (string) (float) $opening])]);
        }
    }

    /**
     * @param  array{valid_to?: string, closing_reading?: int|float|string|null}  $end
     */
    private function start(MeterAssignment $placement, int $occupancyId, string $day, int|float|string $reading, ?string $note, array $end = []): MeterHandover
    {
        $handover = new MeterHandover;
        $handover->forceFill([
            'meter_assignment_id' => $placement->id, 'flat_occupancy_id' => $occupancyId, 'flat_id' => $placement->flat_id,
            'valid_from' => $day, 'opening_reading' => $reading, 'handover_note' => $note, ...$end,
        ])->save();

        return $this->reload($handover);
    }

    /**
     * A handover after a last known reading: the same reading the day after
     * it, and none below it later (unless the meter rolls over).
     *
     * @throws ValidationException when those days are taken or the reading does not fit
     */
    private function followOn(Meter $meter, CarbonInterface $lastDay, ?string $lastReading, CarbonInterface $day, int|float|string $reading): void
    {
        if ($day->lessThanOrEqualTo($lastDay)) {
            throw ValidationException::withMessages(['handed_over_on' => __('metering.handover_ends_later', ['day' => $lastDay->toDateString()])]);
        }
        if ($lastReading === null) {
            return;
        }
        $last = (float) $lastReading;
        if ($day->equalTo($lastDay->copy()->addDay()) && (float) $reading !== $last) {
            throw ValidationException::withMessages(['reading' => __('metering.handover_reading_differs', ['reading' => (string) $last])]);
        }
        if ($meter->rollover_max === null && (float) $reading < $last) {
            throw ValidationException::withMessages(['reading' => __('metering.handover_reading_below', ['reading' => (string) $last])]);
        }
    }

    private function reload(MeterHandover $handover): MeterHandover
    {
        return MeterHandover::query()->withOccupant()->findOrFail($handover->id);
    }
}
