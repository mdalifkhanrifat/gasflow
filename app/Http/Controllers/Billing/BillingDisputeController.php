<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ManageDisputes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\DisputeTableRequest;
use App\Http\Requests\Billing\SaveDisputeRequest;
use App\Http\Resources\Billing\DisputeResource;
use App\Models\Billing\BillingDispute;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The disputes about the invoices of a building, newest first (billing.view):
 * every vendor's for the building's owner, a vendor's own for itself. One is
 * written down for the customer of an own issued invoice (billing.manage).
 */
class BillingDisputeController extends Controller
{
    public function index(DisputeTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);
        $invoices = Invoice::query()->readableIn($record, $tenant->organization()?->id)->select('id');

        return DisputeResource::collection($request->paginate(
            BillingDispute::query()->whereIn('invoice_id', $invoices)->with(['invoice', 'author']),
        ))->additional(['meta' => ['manages' => Gate::allows('manageBilling', $record), 'decides' => Gate::allows('decideBilling', $record)]]);
    }

    public function store(SaveDisputeRequest $request, string $building, string $invoice, TenantContext $tenant, ManageDisputes $disputes): JsonResponse
    {
        $record = Building::allowing('manageBilling', $building);
        $found = Invoice::query()->billedBy($record, $tenant->organization()?->id)->where('public_id', $invoice)->firstOrFail();
        $made = $disputes->open($record, $found, $request->string('category')->toString(), $request->string('description')->toString());

        return (new DisputeResource($made->load(['invoice', 'author'])))->response()->setStatusCode(201);
    }
}
