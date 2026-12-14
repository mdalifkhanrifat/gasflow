<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageFlats;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\UpdateFlatStatusRequest;
use App\Http\Resources\Buildings\FlatResource;
use App\Models\Buildings\Building;

class FlatStatusController extends Controller
{
    /**
     * Puts a flat in use, out of use or under maintenance (flat.manage in its building).
     */
    public function update(UpdateFlatStatusRequest $request, string $building, int $flat, ManageFlats $flats): FlatResource
    {
        return new FlatResource($flats->moveTo(
            Building::allowing('manageFlats', $building)->flats()->live()->findOrFail($flat),
            $request->string('status')->toString(),
        ));
    }
}
