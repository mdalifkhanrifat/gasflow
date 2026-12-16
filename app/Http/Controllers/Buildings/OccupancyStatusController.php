<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageOccupancies;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\CloseOccupancyRequest;
use App\Http\Resources\Buildings\OccupancyResource;

/**
 * Ends or cancels an occupancy; both are final.
 */
class OccupancyStatusController extends Controller
{
    public function update(CloseOccupancyRequest $request, ManageOccupancies $occupancies): OccupancyResource
    {
        /** @var 'ended'|'cancelled' $status */
        $status = $request->string('status')->toString();

        return new OccupancyResource($occupancies->close($request->occupancy(), $status, $request->input('valid_to')));
    }
}
