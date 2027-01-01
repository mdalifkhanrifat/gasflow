<?php

namespace App\Http\Controllers\Tariffs;

use App\Actions\Tariffs\ManageChargeRules;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tariffs\MoveChargeRuleRequest;
use App\Http\Resources\Tariffs\ChargeRuleResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class ChargeRuleStatusController extends Controller
{
    /**
     * Starts or withdraws a charge (tariff.manage, and the permission of
     * that move).
     */
    public function update(MoveChargeRuleRequest $request, string $building, int $charge, ManageChargeRules $charges, TenantContext $tenant): ChargeRuleResource
    {
        $record = Building::allowing('manageTariffs', $building);

        return new ChargeRuleResource($charges->moveTo(
            $record,
            $record->chargeRules()->ofOrganization($tenant->organization()?->id)->findOrFail($charge),
            $request->string('status')->toString(),
            $request->reason(),
        ));
    }
}
