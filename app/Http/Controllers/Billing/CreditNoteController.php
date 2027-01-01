<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ManageCreditNotes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\CreditNoteTableRequest;
use App\Http\Requests\Billing\SaveCreditNoteRequest;
use App\Http\Resources\Billing\CreditNoteResource;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The credit notes on the invoices of a building, newest first
 * (billing.view): every vendor's for the building's owner, a vendor's own for
 * itself. One is written on an own issued invoice (billing.manage) and waits
 * for approval.
 */
class CreditNoteController extends Controller
{
    public function index(CreditNoteTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);
        $invoices = Invoice::query()->readableIn($record, $tenant->organization()?->id)->select('id');

        return CreditNoteResource::collection($request->paginate(
            CreditNote::query()->whereIn('invoice_id', $invoices)->with(['invoice', 'author', 'approver']),
        ))->additional(['meta' => ['manages' => Gate::allows('manageBilling', $record), 'decides' => Gate::allows('decideBilling', $record)]]);
    }

    public function store(SaveCreditNoteRequest $request, string $building, string $invoice, TenantContext $tenant, ManageCreditNotes $notes): JsonResponse
    {
        $record = Building::allowing('manageBilling', $building);
        $found = Invoice::query()->billedBy($record, $tenant->organization()?->id)->where('public_id', $invoice)->firstOrFail();
        $made = $notes->raise($record, $found, $request->amount(), $request->string('reason')->toString());

        return (new CreditNoteResource($made->load(['invoice', 'author', 'approver'])))->response()->setStatusCode(201);
    }
}
