<?php

namespace App\Http\Controllers\Tariffs;

use App\Actions\Tariffs\ManageTariffs;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tariffs\SaveTariffRequest;
use App\Http\Requests\Tariffs\TariffTableRequest;
use App\Http\Resources\Tariffs\TariffResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The gas rates of a building, newest first: every vendor's for its owner, a
 * vendor's own for that vendor; and whether the user drafts (meta.manages)
 * and approves them (meta.decides).
 */
class TariffController extends Controller
{
    public function index(TariffTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewTariffs', $building);

        return TariffResource::collection($request->paginate(
            $record->tariffVersions()->readableIn($record, $tenant->organization()?->id)->with('approver')->getQuery(),
        ))->additional(['meta' => [
            'manages' => Gate::allows('manageTariffs', $record),
            'decides' => Gate::allows('decideTariffs', $record),
        ]]);
    }

    public function store(SaveTariffRequest $request, ManageTariffs $tariffs): JsonResponse
    {
        return (new TariffResource($tariffs->draft($request->building(), $request->details())))->response()->setStatusCode(201);
    }

    public function update(SaveTariffRequest $request, ManageTariffs $tariffs): TariffResource
    {
        return new TariffResource($tariffs->change($request->building(), $request->tariff(), $request->details()));
    }
}
