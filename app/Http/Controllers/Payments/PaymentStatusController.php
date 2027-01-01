<?php

namespace App\Http\Controllers\Payments;

use App\Actions\Payments\ManagePayments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\ReversePaymentRequest;
use App\Http\Resources\Payments\PaymentResource;
use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Services\Tenancy\TenantContext;

class PaymentStatusController extends Controller
{
    /**
     * Takes an own payment back with its reason (payment.record and payment.reverse).
     */
    public function update(ReversePaymentRequest $request, string $building, string $payment, TenantContext $tenant, ManagePayments $payments): PaymentResource
    {
        $record = Building::allowing('recordPayments', $building);
        $found = Payment::query()->collectedBy($record, $tenant->organization()?->id)->where('public_id', $payment)->firstOrFail();
        $payments->reverse($record, $found, $request->string('reason')->toString() ?: null);

        return new PaymentResource(Payment::query()->names()->with(['receiver', 'allocations.invoice', 'allocations.installment.agreement'])->findOrFail($found->id));
    }
}
