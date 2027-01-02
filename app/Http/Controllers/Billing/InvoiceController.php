<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\InvoiceTableRequest;
use App\Http\Resources\Billing\InvoiceResource;
use App\Models\Billing\BillingSetting;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The invoices of a building, newest month first, or of one billing cycle,
 * and one with its lines, credit notes and disputes (billing.view): every
 * vendor's for the building's owner, a vendor's own for itself. Whether the
 * user writes the last two is meta.manages, voids and approves meta.decides,
 * records payments meta.records, gives the customer a link meta.links.
 */
class InvoiceController extends Controller
{
    private const array WHOLE = ['cycle', 'lines', 'creditNotes' => ['author', 'approver'], 'disputes.author'];

    public function index(InvoiceTableRequest $request, TenantContext $tenant, string $building, ?int $cycle = null): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);
        $invoices = Invoice::query()->readableIn($record, $tenant->organization()?->id)->with($request->filled('include') ? self::WHOLE : ['cycle']);
        if ($cycle !== null) {
            $invoices->where('billing_cycle_id', $record->billingCycles()->live()->where('billing_mode', BillingSetting::VENDOR_BILLING)->findOrFail($cycle)->id);
        } elseif (! $request->filled('sort')) {
            $invoices->orderByDesc('billing_cycle_id');
        }

        return InvoiceResource::collection($request->paginate($invoices));
    }

    public function show(TenantContext $tenant, string $building, string $invoice): InvoiceResource
    {
        $record = Building::allowing('viewBilling', $building);

        return (new InvoiceResource(Invoice::query()->readableIn($record, $tenant->organization()?->id)
            ->where('public_id', $invoice)->with(self::WHOLE)->firstOrFail()))
            ->additional(['meta' => ['manages' => Gate::allows('manageBilling', $record), 'decides' => Gate::allows('decideBilling', $record), 'records' => Gate::allows('recordPayments', $record), 'links' => Gate::allows('linkBills', $record)]]);
    }
}
