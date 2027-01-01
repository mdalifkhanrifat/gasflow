<?php

namespace App\Http\Controllers\Tariffs;

use App\Actions\Tariffs\ManageTariffs;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tariffs\MoveTariffRequest;
use App\Http\Resources\Tariffs\TariffResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class TariffStatusController extends Controller
{
    /**
     * Approves or withdraws a rate (tariff.manage, and the permission of
     * that move).
     */
    public function update(MoveTariffRequest $request, string $building, int $tariff, ManageTariffs $tariffs, TenantContext $tenant): TariffResource
    {
        $record = Building::allowing('manageTariffs', $building);

        return new TariffResource($tariffs->moveTo(
            $record,
            $record->tariffVersions()->ofVendor($tenant->organization()?->id)->findOrFail($tariff),
            $request->string('status')->toString(),
            $request->reason(),
        ));
    }
}
