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

/**
 * The invoices of a billing cycle, and one with its lines (billing.view):
 * every vendor's for the building's owner, a vendor's own for itself.
 */
class InvoiceController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function index(InvoiceTableRequest $request, string $building, int $cycle): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);
        $found = $record->billingCycles()->live()->where('billing_mode', BillingSetting::VENDOR_BILLING)->findOrFail($cycle);

        return InvoiceResource::collection($request->paginate(
            $found->invoices()->getQuery()->readableIn($record, $this->tenant->organization()?->id),
        ));
    }

    public function show(string $building, string $invoice): InvoiceResource
    {
        $record = Building::allowing('viewBilling', $building);

        return new InvoiceResource(Invoice::query()->readableIn($record, $this->tenant->organization()?->id)
            ->where('public_id', $invoice)->with('lines')->firstOrFail());
    }
}
