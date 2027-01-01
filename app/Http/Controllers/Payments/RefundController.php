<?php

namespace App\Http\Controllers\Payments;

use App\Actions\Payments\ManageRefunds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\RefundTableRequest;
use App\Http\Requests\Payments\RequestRefundRequest;
use App\Http\Resources\Payments\RefundResource;
use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Models\Payments\Refund;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The refunds asked for in a building, newest first (billing.view): every
 * vendor's for the building's owner, a vendor's own for itself. One is asked
 * for on an own payment (payment.record) and waits for approval.
 */
class RefundController extends Controller
{
    public function index(RefundTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);
        $payments = Payment::query()->readableIn($record, $tenant->organization()?->id)->select('payments.id');

        return RefundResource::collection($request->paginate(
            Refund::query()->live()->whereIn('payment_id', $payments)->with(['payment' => fn ($payment) => $payment->names(), 'author', 'approver']),
        ));
    }

    public function store(RequestRefundRequest $request, string $building, string $payment, TenantContext $tenant, ManageRefunds $refunds): JsonResponse
    {
        $record = Building::allowing('recordPayments', $building);
        $found = Payment::query()->collectedBy($record, $tenant->organization()?->id)->where('public_id', $payment)->firstOrFail();
        $made = $refunds->request($found, $request->amount(), $request->string('reason')->toString());

        return (new RefundResource($made->load(['author', 'approver'])))->response()->setStatusCode(201);
    }
}
