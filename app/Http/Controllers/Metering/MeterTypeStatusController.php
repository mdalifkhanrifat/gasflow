<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ManageMeterTypes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\UpdateMeterTypeStatusRequest;
use App\Http\Resources\Metering\MeterTypeResource;
use App\Models\Metering\MeterType;

class MeterTypeStatusController extends Controller
{
    /**
     * Switches a meter type on or off (platform.catalogue.manage); its
     * meters keep it either way.
     */
    public function update(UpdateMeterTypeStatusRequest $request, string $meterType, ManageMeterTypes $types): MeterTypeResource
    {
        $types->moveTo(MeterType::findLive($meterType), $request->string('status')->toString());

        return new MeterTypeResource(MeterType::findLive($meterType));
    }
}
