<?php

namespace App\Http\Controllers\Tariffs;

use App\Actions\Tariffs\ManageChargeRules;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tariffs\ChargeRuleTableRequest;
use App\Http\Requests\Tariffs\SaveChargeRuleRequest;
use App\Http\Resources\Tariffs\ChargeRuleResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * What is added to the gas bills of a building, newest first, read as its
 * rates (TariffController).
 */
class ChargeRuleController extends Controller
{
    public function index(ChargeRuleTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewTariffs', $building);

        return ChargeRuleResource::collection($request->paginate(
            $record->chargeRules()->readableIn($record, $tenant->organization()?->id)->getQuery(),
        ))->additional(['meta' => [
            'manages' => Gate::allows('manageTariffs', $record),
            'decides' => Gate::allows('decideTariffs', $record),
        ]]);
    }

    public function store(SaveChargeRuleRequest $request, ManageChargeRules $charges): JsonResponse
    {
        return (new ChargeRuleResource($charges->draft($request->building(), $request->details())))->response()->setStatusCode(201);
    }

    public function update(SaveChargeRuleRequest $request, ManageChargeRules $charges): ChargeRuleResource
    {
        return new ChargeRuleResource($charges->change($request->charge(), $request->details()));
    }
}
