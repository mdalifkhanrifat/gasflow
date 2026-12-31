<?php

namespace App\Http\Controllers\Supply;

use App\Actions\Supply\ManageSupplyReceipts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supply\MoveSupplyReceiptRequest;
use App\Http\Resources\Supply\SupplyReceiptResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class SupplyReceiptStatusController extends Controller
{
    /**
     * Records, verifies or cancels a receipt (gas_supply.record, and the
     * permission of that move).
     */
    public function update(MoveSupplyReceiptRequest $request, string $building, int $receipt, ManageSupplyReceipts $receipts, TenantContext $tenant): SupplyReceiptResource
    {
        $record = Building::allowing('manageSupply', $building);
        $reason = $request->validated('reason');

        return new SupplyReceiptResource($receipts->moveTo(
            $record,
            $record->gasSupplyReceipts()->ofVendor($tenant->organization()?->id)->findOrFail($receipt),
            $request->string('status')->toString(),
            is_string($reason) ? $reason : null,
        ));
    }
}
