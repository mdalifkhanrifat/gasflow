<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManageSaasInvoices;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\CreateSaasPaymentRequest;
use App\Http\Resources\Subscriptions\SaasInvoiceResource;
use App\Models\Subscriptions\SaasInvoice;
use Illuminate\Http\JsonResponse;

class PlatformSaasPaymentController extends Controller
{
    /**
     * Records a payment on an open invoice; the answer is the invoice with
     * its new balance, status and payments.
     */
    public function store(CreateSaasPaymentRequest $request, ManageSaasInvoices $invoices, int $invoice): JsonResponse
    {
        $record = SaasInvoice::query()->live()->findOrFail($invoice);
        $invoices->pay(
            $record,
            $request->money('amount'),
            $request->string('method')->toString(),
            $request->status(),
            $request->filled('provider_reference') ? $request->string('provider_reference')->toString() : null,
            $request->paidAt(),
        );

        return SaasInvoiceResource::make(SaasInvoice::listedForPlatform($invoice))->response()->setStatusCode(201);
    }
}
