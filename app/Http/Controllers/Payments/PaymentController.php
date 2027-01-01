<?php

namespace App\Http\Controllers\Payments;

use App\Actions\Payments\ManagePayments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\PaymentTableRequest;
use App\Http\Requests\Payments\RecordPaymentRequest;
use App\Http\Resources\Payments\PaymentResource;
use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The money received from the customers of a building, newest first
 * (billing.view): every vendor's for the building's owner, a vendor's own for
 * itself. Recorded with payment.record (meta.manages), taken back with
 * payment.reverse (meta.decides).
 */
class PaymentController extends Controller
{
    public function index(PaymentTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);

        return PaymentResource::collection($request->paginate(
            Payment::query()->readableIn($record, $tenant->organization()?->id)->names()->with('receiver'),
        ))->additional(['meta' => $this->may($record)]);
    }

    public function show(string $building, string $payment, TenantContext $tenant): PaymentResource
    {
        $record = Building::allowing('viewBilling', $building);
        $found = Payment::query()->readableIn($record, $tenant->organization()?->id)->names()->with(['receiver', 'allocations.invoice', 'allocations.installment.agreement', 'refunds' => ['author', 'approver']])
            ->where('public_id', $payment)->firstOrFail();

        return (new PaymentResource($found))->additional(['meta' => $this->may($record)]);
    }

    public function store(RecordPaymentRequest $request, ManagePayments $payments): JsonResponse
    {
        $made = $payments->receive($request->building(), $request->vendor(), $request->received());

        return (new PaymentResource(Payment::query()->names()->with(['receiver', 'allocations.invoice', 'allocations.installment.agreement'])->findOrFail($made->id)))->response()->setStatusCode(201);
    }

    /** @return array{manages: bool, decides: bool} */
    private function may(Building $building): array
    {
        $manages = Gate::allows('recordPayments', $building);

        return ['manages' => $manages, 'decides' => $manages && Gate::allows('payment.reverse', $building)];
    }
}
