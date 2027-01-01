<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\BillPreviewResource;
use App\Models\Buildings\Building;
use App\Services\Billing\MonthlyBills;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * What the user's organization would bill now for the month a reading period
 * closes (billing.manage). Nothing is written; meta.cycle_id is the month's
 * billing cycle once there is one.
 */
class BillPreviewController extends Controller
{
    public function show(string $building, int $period, TenantContext $tenant): BillPreviewResource
    {
        $record = Building::allowing('manageBilling', $building);
        $found = $record->readingPeriods()->live()->findOrFail($period);
        $vendor = $tenant->organization() ?? throw new AuthorizationException;
        $cycleId = $record->billingCycles()->ofVendor($vendor)->where('reading_period_id', $found->id)->value('id');

        return (new BillPreviewResource(MonthlyBills::of($record, $found, $vendor)))
            ->additional(['meta' => ['cycle_id' => $cycleId]]);
    }
}
