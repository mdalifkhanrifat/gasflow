<?php

namespace App\Http\Controllers\Payments;

use App\Actions\Payments\ManageRefunds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\MoveRefundRequest;
use App\Http\Resources\Payments\RefundResource;
use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Models\Payments\Refund;
use App\Services\Tenancy\TenantContext;

class RefundStatusController extends Controller
{
    /**
     * Approves or rejects a refund of an own payment, or says how it was
     * given (payment.record and payment.refund).
     */
    public function update(MoveRefundRequest $request, string $building, int $refund, TenantContext $tenant, ManageRefunds $refunds): RefundResource
    {
        $record = Building::allowing('recordPayments', $building);
        $found = Refund::query()->live()->whereIn('payment_id', Payment::query()->collectedBy($record, $tenant->organization()?->id)->select('payments.id'))->findOrFail($refund);
        $given = $request->given();
        $given === null
            ? $refunds->decide($record, $found, $request->string('status')->toString(), $request->string('reason')->toString() ?: null)
            : $refunds->give($record, $found, $given);

        return new RefundResource($found->refresh()->load(['author', 'approver']));
    }
}
