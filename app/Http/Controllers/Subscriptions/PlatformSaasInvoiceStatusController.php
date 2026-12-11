<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSaasInvoices;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdateSaasInvoiceStatusRequest;
use App\Http\Resources\Subscriptions\SaasInvoiceResource;
use App\Models\Subscriptions\SaasInvoice;

class PlatformSaasInvoiceStatusController extends Controller
{
    /**
     * Voids an invoice nothing has paid, or marks an owing one overdue.
     */
    public function update(UpdateSaasInvoiceStatusRequest $request, ManageSaasInvoices $invoices, int $invoice): SaasInvoiceResource
    {
        $record = SaasInvoice::query()->live()->findOrFail($invoice);
        $invoices->moveTo($record, $request->string('status')->toString(), $request->filled('reason') ? $request->string('reason')->toString() : null);

        return SaasInvoiceResource::make(SaasInvoice::listedForPlatform($invoice));
    }
}
