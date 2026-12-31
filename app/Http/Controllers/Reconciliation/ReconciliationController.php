<?php

namespace App\Http\Controllers\Reconciliation;

use App\Actions\Reconciliation\ReconcileMeters;
use App\Http\Controllers\Controller;
use App\Http\Resources\Reconciliation\PeriodReconciliationResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * How the main meter of a building compares with its other meters in one
 * reading period, reconciled yet or not, and whether the user reconciles
 * (meta.manages).
 */
class ReconciliationController extends Controller
{
    public function show(string $building, int $period): PeriodReconciliationResource
    {
        $record = Building::allowing('viewReconciliation', $building);

        return (new PeriodReconciliationResource($record->readingPeriods()->live()->findOrFail($period)))
            ->additional(['meta' => ['manages' => Gate::allows('reviewReconciliation', $record)]]);
    }

    /**
     * The server works out all of it, so nothing is sent.
     */
    public function store(string $building, int $period, ReconcileMeters $meters): JsonResponse
    {
        $record = Building::allowing('reviewReconciliation', $building);
        $found = $record->readingPeriods()->live()->findOrFail($period);
        $meters->make($record, $found);

        return (new PeriodReconciliationResource($found))->response()->setStatusCode(201);
    }
}
