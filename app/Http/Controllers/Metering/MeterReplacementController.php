<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\PlaceMeters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\ReplaceMeterRequest;
use App\Http\Resources\Metering\MeterResource;
use Illuminate\Http\JsonResponse;

class MeterReplacementController extends Controller
{
    /**
     * Puts a new meter in the place of this one; answers with the new one.
     */
    public function store(ReplaceMeterRequest $request, PlaceMeters $places): JsonResponse
    {
        /** @var array{replaced_on: string, closing_reading?: int|float|string|null, reason?: string|null, meter: array<string, mixed>} $details */
        $details = $request->validated();

        return (new MeterResource($places->replace($request->building(), $request->meter(), $details)))->response()->setStatusCode(201);
    }
}
