<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageOccupancies;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\CloseOccupancyRequest;
use App\Http\Resources\Buildings\OccupancyResource;

/**
 * Ends or cancels an occupancy; both are final. Ending one that a meter is
 * billed to takes its last reading.
 */
class OccupancyStatusController extends Controller
{
    public function update(CloseOccupancyRequest $request, ManageOccupancies $occupancies): OccupancyResource
    {
        /** @var 'ended'|'cancelled' $status */
        $status = $request->string('status')->toString();

        /** @var array{valid_to?: string|null, closing_reading?: int|float|string|null, reason?: string|null} $details */
        $details = $request->validated();

        return new OccupancyResource($occupancies->close($request->occupancy(), $status,
            $details['valid_to'] ?? null, $details['closing_reading'] ?? null, $details['reason'] ?? null));
    }
}
