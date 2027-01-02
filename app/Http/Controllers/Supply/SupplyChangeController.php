<?php

namespace App\Http\Controllers\Supply;

use App\Actions\Supply\ManageSupplyChanges;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supply\RecordSupplyChangeRequest;
use App\Http\Requests\Supply\SupplyChangeTableRequest;
use App\Http\Resources\Supply\SupplyChangeResource;
use App\Models\Buildings\Building;
use App\Models\Tenancy\BuildingAccessGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * When a building got other gas, newest first, with the readings taken then,
 * and whether the user records changes (meta.manages), verifies and cancels
 * them (meta.decides) and brings in another vendor (meta.changes_vendor).
 */
class SupplyChangeController extends Controller
{
    public function index(SupplyChangeTableRequest $request, string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewSupply', $building);
        $manages = Gate::allows('recordSupplyChanges', $record);

        return SupplyChangeResource::collection($request->paginate($record->supplyChanges()->withDetail()->getQuery()))
            ->additional(['meta' => [
                'manages' => $manages,
                'decides' => Gate::allows('decideSupplyChanges', $record),
                // Companies written before, to choose from.
                'suppliers' => $manages ? $record->gasSuppliers() : [],
                'changes_vendor' => $manages && Gate::allows('manageOwnership', $record) && Gate::allows('create', BuildingAccessGrant::class),
            ]]);
    }

    public function store(RecordSupplyChangeRequest $request, ManageSupplyChanges $changes): JsonResponse
    {
        return (new SupplyChangeResource($changes->record($request->building(), $request->details())))->response()->setStatusCode(201);
    }
}
