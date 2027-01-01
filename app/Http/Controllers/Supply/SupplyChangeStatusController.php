<?php

namespace App\Http\Controllers\Supply;

use App\Actions\Supply\ManageSupplyChanges;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supply\MoveSupplyChangeRequest;
use App\Http\Resources\Supply\SupplyChangeResource;
use App\Models\Buildings\Building;

class SupplyChangeStatusController extends Controller
{
    /**
     * Verifies or cancels a change (supply_change.verify), also one's own,
     * until its days are billed.
     */
    public function update(MoveSupplyChangeRequest $request, string $building, int $change, ManageSupplyChanges $changes): SupplyChangeResource
    {
        $record = Building::allowing('recordSupplyChanges', $building);
        $reason = $request->validated('reason');

        return new SupplyChangeResource($changes->moveTo(
            $record,
            $record->supplyChanges()->live()->findOrFail($change),
            $request->string('status')->toString(),
            is_string($reason) ? $reason : null,
        ));
    }
}
