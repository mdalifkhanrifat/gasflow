<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSaasInvoices;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdateSaasPaymentStatusRequest;
use App\Http\Resources\Subscriptions\SaasInvoiceResource;
use App\Models\Subscriptions\SaasInvoice;
use App\Models\Subscriptions\SaasPayment;

class PlatformSaasPaymentStatusController extends Controller
{
    /**
     * Decides a pending payment or refunds a succeeded one; the answer is
     * the invoice with its new balance, status and payments.
     */
    public function update(UpdateSaasPaymentStatusRequest $request, ManageSaasInvoices $invoices, int $invoice, int $payment): SaasInvoiceResource
    {
        $record = SaasInvoice::query()->live()->findOrFail($invoice);
        /** @var SaasPayment $paymentRecord */
        $paymentRecord = $record->payments()->live()->findOrFail($payment);
        $invoices->movePayment($record, $paymentRecord, $request->string('status')->toString(), $request->filled('reason') ? $request->string('reason')->toString() : null);

        return SaasInvoiceResource::make(SaasInvoice::listedForPlatform($invoice));
    }
}
