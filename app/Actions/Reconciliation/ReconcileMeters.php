<?php

namespace App\Actions\Reconciliation;

use App\Models\Buildings\Building;
use App\Models\Metering\ReadingPeriod;
use App\Models\Reconciliation\MeterReconciliation;
use App\Services\Reconciliation\PeriodBalance;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reconciles the main meter of a building with its other meters once their
 * period is approved, and decides on it (reconciliation.review; V7.58). A
 * variance within the tolerance is accepted, one above it adjusted with a
 * note, never by itself and never billed to anyone (owner, 2026-12-27); any
 * may be rejected with a note and made again. The database holds the period,
 * the totals and the note too; the tolerance and the single main meter only
 * this class.
 */
final class ReconcileMeters
{
    /**
     * @throws ValidationException when it cannot be worked out, or was made already
     */
    public function make(Building $building, ReadingPeriod $period): void
    {
        DB::transaction(function () use ($building, $period): void {
            $period = $this->lock($building, $period);
            if ($period->reconciliation()->exists()) {
                $this->refuse('reconciliation', 'metering.reconciliation_exists');
            }
            $balance = PeriodBalance::of($period);
            if ($balance->blocker !== null || $balance->mainMeter === null) {
                $this->refuse('reconciliation', "metering.reconciliation_{$balance->blocker}");
            }

            (new MeterReconciliation)->forceFill([
                'building_id' => $building->id, 'reading_period_id' => $period->id, 'main_meter_id' => $balance->mainMeter['id'],
                'main_consumption' => $balance->mainConsumption, 'submeter_total' => $balance->submeterTotal, 'variance' => $balance->variance,
            ])->save();
        });
    }

    /**
     * @param  'accepted'|'adjusted'|'rejected'  $decision
     *
     * @throws ValidationException when none waits, or the variance asks for another decision
     */
    public function decide(Building $building, ReadingPeriod $period, string $decision, ?string $note): void
    {
        DB::transaction(function () use ($building, $period, $decision, $note): void {
            $period = $this->lock($building, $period);
            $reconciliation = $period->reconciliation()->first();
            if ($reconciliation?->status !== 'pending_review') {
                $this->refuse('decision', 'metering.reconciliation_not_waiting');
            }
            $within = PeriodBalance::of($period)->withinTolerance === true;
            if ($decision === ($within ? 'adjusted' : 'accepted')) {
                $this->refuse('decision', $within ? 'metering.reconciliation_within' : 'metering.reconciliation_above');
            }

            $reconciliation->forceFill(['resolution_note' => $note])->save();
            $reconciliation->transitionTo($decision, $note);
        });
    }

    /**
     * One change at a time per period: the first reconciliation has no row to lock.
     */
    private function lock(Building $building, ReadingPeriod $period): ReadingPeriod
    {
        return $building->readingPeriods()->live()->lockForUpdate()->findOrFail($period->id);
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message, ['percent' => PeriodBalance::tolerance()])]);
    }
}
