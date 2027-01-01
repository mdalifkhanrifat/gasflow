<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\MoveBills;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\MoveInvoiceRequest;
use App\Http\Resources\Billing\InvoiceResource;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class InvoiceStatusController extends Controller
{
    /**
     * Voids one of the vendor's own invoices before it is issued
     * (billing.manage and invoice.void), whose use can then be billed
     * again, or writes off what is due on an issued one (invoice.write_off).
     */
    public function update(MoveInvoiceRequest $request, string $building, string $invoice, TenantContext $tenant, MoveBills $bills): InvoiceResource
    {
        $record = Building::allowing('manageBilling', $building);
        $found = Invoice::query()->billedBy($record, $tenant->organization()?->id)->where('public_id', $invoice)->firstOrFail();
        $request->validated('status') === 'written_off'
            ? $bills->writeOff($record, $found, $request->reason())
            : $bills->voidInvoice($record, $found, $request->reason());

        return new InvoiceResource($found->refresh()->load(['cycle', 'lines']));
    }
}
