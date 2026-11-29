<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\ChooseBuilding;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\ChooseBuildingRequest;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Response;

class BuildingContextController extends Controller
{
    /**
     * Work in one building of the current organization (or all of them) from the next request on.
     */
    public function update(ChooseBuildingRequest $request, TenantContext $tenant, ChooseBuilding $choose): Response
    {
        $building = $request->input('building');

        $choose->handle($tenant->organization(), is_string($building) ? $building : null, $request->session());

        return response()->noContent();
    }
}
