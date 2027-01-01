<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\MoveBills;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\MoveBillingCycleRequest;
use App\Http\Resources\Billing\BillingCycleResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

class BillingCycleStatusController extends Controller
{
    /**
     * Approves, issues, locks, sends back or cancels a cycle with its
     * invoices (billing.manage, and the permission of that move).
     */
    public function update(MoveBillingCycleRequest $request, string $building, int $cycle, TenantContext $tenant, MoveBills $bills): BillingCycleResource
    {
        $record = Building::allowing('manageBilling', $building);
        $vendor = $tenant->organization() ?? throw new AuthorizationException;
        $bills->moveCycle($record, $record->billingCycles()->ofVendor($vendor)->findOrFail($cycle), $vendor, $request->string('status')->toString(), $request->reason());

        return new BillingCycleResource($record->billingCycles()->withBills($record, $vendor->id)->findOrFail($cycle));
    }
}
