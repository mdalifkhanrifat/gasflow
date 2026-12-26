<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ManageMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\UpdateMeterStatusRequest;
use App\Http\Resources\Metering\MeterResource;
use App\Models\Buildings\Building;

class MeterStatusController extends Controller
{
    /**
     * Puts a meter in use, out of use or marks it faulty (meter.manage in its building).
     */
    public function update(UpdateMeterStatusRequest $request, string $building, int $meter, ManageMeters $meters): MeterResource
    {
        /** @var 'active'|'inactive'|'faulty' $status */
        $status = $request->string('status')->toString();

        return new MeterResource($meters->moveTo(Building::allowing('manageMeters', $building)->meters()->live()->findOrFail($meter), $status));
    }
}
