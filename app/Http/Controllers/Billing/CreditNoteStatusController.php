<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ManageCreditNotes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\MoveCreditNoteRequest;
use App\Http\Resources\Billing\CreditNoteResource;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;

class CreditNoteStatusController extends Controller
{
    /**
     * Approves, rejects or voids one on an own invoice (billing.manage, and
     * the permission of that move).
     */
    public function update(MoveCreditNoteRequest $request, string $building, int $note, TenantContext $tenant, ManageCreditNotes $notes): CreditNoteResource
    {
        $record = Building::allowing('manageBilling', $building);
        $invoices = Invoice::query()->billedBy($record, $tenant->organization()?->id)->select('id');
        $found = CreditNote::query()->whereIn('invoice_id', $invoices)->findOrFail($note);
        $notes->move($record, $found, $request->string('status')->toString(), $request->reason());

        return new CreditNoteResource($found->refresh()->load(['invoice', 'author', 'approver']));
    }
}
