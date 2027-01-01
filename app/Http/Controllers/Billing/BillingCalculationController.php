<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CalculateBills;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\BillingCycleResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

class BillingCalculationController extends Controller
{
    /**
     * Calculates the bills of a cycle in review again (billing.manage):
     * nothing is sent. Answers with how many were drafted and voided.
     */
    public function update(string $building, int $cycle, TenantContext $tenant, CalculateBills $bills): BillingCycleResource
    {
        $record = Building::allowing('manageBilling', $building);
        $vendor = $tenant->organization() ?? throw new AuthorizationException;
        $outcome = $bills->again($record, $record->billingCycles()->ofVendor($vendor)->findOrFail($cycle), $vendor);

        return (new BillingCycleResource($record->billingCycles()->withBills($record, $vendor->id)->findOrFail($cycle)))
            ->additional(['meta' => ['drafted' => $outcome['drafted'], 'voided' => $outcome['voided']]]);
    }
}
