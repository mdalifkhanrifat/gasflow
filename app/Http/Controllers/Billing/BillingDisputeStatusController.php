<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ManageDisputes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\MoveDisputeRequest;
use App\Http\Resources\Billing\DisputeResource;
use App\Models\Billing\BillingDispute;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class BillingDisputeStatusController extends Controller
{
    /**
     * Looks into one on an own invoice, or ends it with its answer
     * (billing.manage).
     */
    public function update(MoveDisputeRequest $request, string $building, int $dispute, TenantContext $tenant, ManageDisputes $disputes): DisputeResource
    {
        $record = Building::allowing('manageBilling', $building);
        $invoices = Invoice::query()->billedBy($record, $tenant->organization()?->id)->select('id');
        $found = BillingDispute::query()->whereIn('invoice_id', $invoices)->findOrFail($dispute);
        $disputes->move($record, $found, $request->string('status')->toString(), $request->resolution());

        return new DisputeResource($found->refresh()->load(['invoice', 'author']));
    }
}
