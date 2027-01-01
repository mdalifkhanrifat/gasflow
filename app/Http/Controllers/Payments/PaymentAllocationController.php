<?php

namespace App\Http\Controllers\Payments;

use App\Actions\Payments\ManagePayments;
use App\Http\Controllers\Controller;
use App\Http\Resources\Payments\PaymentResource;
use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

class PaymentAllocationController extends Controller
{
    /**
     * Puts what is left of an own payment on the customer's oldest bills
     * (payment.record).
     */
    public function store(string $building, string $payment, TenantContext $tenant, ManagePayments $payments): JsonResponse
    {
        $record = Building::allowing('recordPayments', $building);
        $found = Payment::query()->collectedBy($record, $tenant->organization()?->id)->where('public_id', $payment)->firstOrFail();
        $payments->useAdvance($record, $found);

        return (new PaymentResource(Payment::query()->names()->with(['receiver', 'allocations.invoice', 'allocations.installment.agreement', 'refunds' => ['author', 'approver']])->findOrFail($found->id)))
            ->response()->setStatusCode(201);
    }
}
