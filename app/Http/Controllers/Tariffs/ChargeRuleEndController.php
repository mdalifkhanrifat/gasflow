<?php

namespace App\Http\Controllers\Tariffs;

use App\Actions\Tariffs\ManageChargeRules;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tariffs\EndChargeRuleRequest;
use App\Http\Resources\Tariffs\ChargeRuleResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class ChargeRuleEndController extends Controller
{
    /**
     * Sets or clears the last day of an active charge (tariff.approve).
     */
    public function update(EndChargeRuleRequest $request, string $building, int $charge, ManageChargeRules $charges, TenantContext $tenant): ChargeRuleResource
    {
        $record = Building::allowing('decideTariffs', $building);
        $lastDay = $request->validated('effective_to');

        return new ChargeRuleResource($charges->endOn(
            $record,
            $record->chargeRules()->ofOrganization($tenant->organization()?->id)->findOrFail($charge),
            is_string($lastDay) ? $lastDay : null,
        ));
    }
}
