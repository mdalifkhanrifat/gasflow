<?php

namespace App\Http\Controllers\Reconciliation;

use App\Actions\Reconciliation\ReconcileMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reconciliation\DecideReconciliationRequest;
use App\Http\Resources\Reconciliation\PeriodReconciliationResource;

class ReconciliationDecisionController extends Controller
{
    /**
     * Accepts, adjusts or rejects the reconciliation that waits.
     */
    public function update(DecideReconciliationRequest $request, ReconcileMeters $meters): PeriodReconciliationResource
    {
        /** @var array{decision: 'accepted'|'adjusted'|'rejected', note?: string|null} $details */
        $details = $request->validated();
        $meters->decide($request->building(), $request->period(), $details['decision'], $details['note'] ?? null);

        return new PeriodReconciliationResource($request->period());
    }
}
