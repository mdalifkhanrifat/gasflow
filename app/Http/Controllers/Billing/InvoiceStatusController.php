<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\MoveBills;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\VoidInvoiceRequest;
use App\Http\Resources\Billing\InvoiceResource;
use App\Models\Billing\BillingSetting;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class InvoiceStatusController extends Controller
{
    /**
     * Voids one of the vendor's own invoices before it is issued
     * (billing.manage and invoice.void). Its use can then be billed again.
     */
    public function update(VoidInvoiceRequest $request, string $building, string $invoice, TenantContext $tenant, MoveBills $bills): InvoiceResource
    {
        $record = Building::allowing('manageBilling', $building);
        $found = Invoice::query()->live()->where('building_id', $record->id)->where('billing_mode', BillingSetting::VENDOR_BILLING)
            ->where('gas_vendor_organization_id', $tenant->organization()?->id)->where('public_id', $invoice)->firstOrFail();
        $bills->voidInvoice($record, $found, $request->reason());

        return new InvoiceResource($found->refresh()->load(['cycle', 'lines']));
    }
}
