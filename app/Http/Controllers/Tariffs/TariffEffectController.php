<?php

namespace App\Http\Controllers\Tariffs;

use App\Actions\Tariffs\TryTariff;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\PriceDifferenceResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TariffEffectController extends Controller
{
    /** What approving a drafted rate would change on issued bills (tariff.approve); nothing is written. */
    public function show(string $building, int $tariff, TenantContext $tenant, TryTariff $try): AnonymousResourceCollection
    {
        $record = Building::allowing('manageTariffs', $building);
        $found = $record->tariffVersions()->ofVendor($tenant->organization()?->id)->findOrFail($tariff);

        return PriceDifferenceResource::collection($try->approve($record, $found));
    }
}
