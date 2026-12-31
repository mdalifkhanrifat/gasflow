<?php

namespace App\Http\Resources\Reconciliation;

use App\Models\Metering\MeterAssignment;
use App\Models\Metering\ReadingPeriod;
use App\Models\Reconciliation\MeterReconciliation;
use App\Services\Reconciliation\PeriodBalance;
use App\Services\Supply\SuppliedGas;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The balance of a reading period, or what stands in its way (blocker), its
 * reconciliation, the rejected ones before it, and the meters whose use the
 * balance lacks: those not read (missing) and those taken out before the
 * last day without a closing reading (ended). unread_use is what the balance
 * counts though no reading has it. Of each at most LISTED are named. The gas supplied in
 * the period is null for whoever may not see it (SuppliedGas).
 *
 * @mixin ReadingPeriod
 */
class PeriodReconciliationResource extends JsonResource
{
    private const int LISTED = 50;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $balance = PeriodBalance::of($this->resource);
        $current = $this->reconciliation()->with('reviewer')->first();
        $missing = $this->placements()->where('meter_assignments.reading_state', 'missing')->orderBy('meter_assignments.meter_number');
        $ended = $this->endedPlacements()->with(['meter', 'flat'])->orderBy('valid_to')->orderBy('id');

        return [
            'period_id' => $this->id,
            'blocker' => $balance->blocker,
            'main_meter' => $balance->mainMeter,
            'main_consumption' => $balance->mainConsumption,
            'submeter_total' => $balance->submeterTotal,
            'variance' => $balance->variance,
            'variance_percent' => $balance->percent,
            'tolerance_percent' => PeriodBalance::tolerance(),
            'within_tolerance' => $balance->withinTolerance,
            'supplied' => app(SuppliedGas::class)->in($this->resource),
            'reconciliation' => $current === null ? null : $this->decided($current),
            'rejected' => $this->reconciliations()->where('status', 'rejected')->with('reviewer')->orderBy('id')->get()
                ->map(fn (MeterReconciliation $rejected): array => $this->decided($rejected))->all(),
            'unread_use' => ['total' => count($balance->unreadUse), 'meters' => array_slice($balance->unreadUse, 0, self::LISTED)],
            'missing' => [
                'total' => $missing->count(),
                'meters' => $missing->limit(self::LISTED)->get()->map(fn (MeterAssignment $placement): array => [
                    'meter_number' => $placement->meter_number, 'flat' => $placement->flat_code,
                ])->all(),
            ],
            'ended' => [
                'total' => $ended->count(),
                'meters' => $ended->limit(self::LISTED)->get()->map(fn (MeterAssignment $placement): array => [
                    'meter_number' => $placement->meter?->meter_number, 'flat' => $placement->flat?->code,
                    'last_day' => $placement->valid_to?->toDateString(),
                ])->all(),
            ],
        ];
    }

    /**
     * @return array<string, mixed> decided_by is null too for someone the reader does not see
     */
    private function decided(MeterReconciliation $reconciliation): array
    {
        $reviewer = $reconciliation->reviewer;

        return [
            'id' => $reconciliation->id,
            'status' => $reconciliation->status,
            'note' => $reconciliation->resolution_note,
            'made_at' => $reconciliation->created_at->toIso8601String(),
            'decided_by' => $reviewer === null ? null : ['id' => $reviewer->public_id, 'name' => $reviewer->name],
            'decided_at' => $reconciliation->reviewed_at?->toIso8601String(),
        ];
    }
}
