<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageBuildings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\UpdateBuildingStatusRequest;
use App\Http\Resources\Buildings\BuildingProfileResource;
use App\Models\Buildings\Building;

class BuildingStatusController extends Controller
{
    /**
     * Opens, suspends or archives a building the organization owns (building.update).
     */
    public function update(UpdateBuildingStatusRequest $request, string $building, ManageBuildings $buildings): BuildingProfileResource
    {
        return new BuildingProfileResource(
            $buildings->moveTo(Building::changeable($building), $request->string('status')->toString()),
        );
    }
}
