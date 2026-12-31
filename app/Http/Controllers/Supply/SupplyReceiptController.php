<?php

namespace App\Http\Controllers\Supply;

use App\Actions\Supply\ManageSupplyReceipts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supply\SaveSupplyReceiptRequest;
use App\Http\Requests\Supply\SupplyReceiptTableRequest;
use App\Http\Resources\Supply\SupplyReceiptResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The gas the request's organization bought for a building, newest first,
 * and whether the user writes receipts (meta.manages) and sees what was paid
 * (meta.shows_costs). Another organization, the owner too, finds none.
 */
class SupplyReceiptController extends Controller
{
    public function index(SupplyReceiptTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewSupply', $building);

        return SupplyReceiptResource::collection($request->paginate(
            $record->gasSupplyReceipts()->ofVendor($tenant->organization()?->id)->with('recorder')->getQuery(),
        ))->additional(['meta' => [
            'manages' => Gate::allows('manageSupply', $record),
            'shows_costs' => Gate::allows('viewSupplyCosts', $record),
        ]]);
    }

    public function store(SaveSupplyReceiptRequest $request, ManageSupplyReceipts $receipts): JsonResponse
    {
        return (new SupplyReceiptResource($receipts->enter($request->building(), $request->details())))->response()->setStatusCode(201);
    }

    public function update(SaveSupplyReceiptRequest $request, ManageSupplyReceipts $receipts): SupplyReceiptResource
    {
        return new SupplyReceiptResource($receipts->change($request->building(), $request->receipt(), $request->details()));
    }
}
