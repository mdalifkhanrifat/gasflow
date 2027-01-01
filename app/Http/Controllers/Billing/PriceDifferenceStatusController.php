<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SettlePriceDifferences;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\WaivePriceDifferenceRequest;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLine;
use App\Models\Billing\PriceAdjustment;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PriceDifferenceStatusController extends Controller
{
    /** Waives one of the vendor's own that waits for the next bill (tariff.retro). */
    public function update(WaivePriceDifferenceRequest $request, string $building, int $difference, TenantContext $tenant, SettlePriceDifferences $settle): Response
    {
        $record = Building::allowing('manageBilling', $building);
        Gate::authorize('tariff.retro', $record);
        $lines = InvoiceLine::query()->whereIn('invoice_id', Invoice::query()->billedBy($record, $tenant->organization()?->id)->select('id'))->select('id');
        $settle->waive($record, PriceAdjustment::query()->whereIn('original_invoice_line_id', $lines)->findOrFail($difference), $request->string('reason')->toString());

        return response()->noContent();
    }
}
