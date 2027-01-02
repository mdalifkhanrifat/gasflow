<?php

namespace App\Http\Controllers\Portal;

use App\Actions\Portal\ManageGuestLinks;
use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\GuestLinkResource;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Portal\GuestLink;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The link of one bill, for the vendor that billed it (billing.manage, on a
 * plan with guest links). Its address is given once, when it is made.
 */
class GuestLinkController extends Controller
{
    public function show(string $building, string $invoice, TenantContext $tenant): JsonResponse
    {
        $link = GuestLink::query()->open()->with('author')->where('invoice_id', $this->invoice($building, $invoice, $tenant)->id)->first();

        return new JsonResponse(['data' => $link === null ? null : new GuestLinkResource($link)]);
    }

    public function store(string $building, string $invoice, TenantContext $tenant, ManageGuestLinks $links): JsonResponse
    {
        [$link, $token] = $links->make($this->invoice($building, $invoice, $tenant));

        // After the #, the browser sends the token to no server and no log keeps it.
        return (new GuestLinkResource($link->load('author')))->additional(['meta' => ['url' => url('/bill').'#'.$token]])
            ->response()->setStatusCode(201);
    }

    public function destroy(string $building, string $invoice, TenantContext $tenant, ManageGuestLinks $links): Response
    {
        $links->revoke($this->invoice($building, $invoice, $tenant));

        return response()->noContent();
    }

    private function invoice(string $building, string $invoice, TenantContext $tenant): Invoice
    {
        $record = Building::allowing('linkBills', $building);

        return Invoice::query()->billedBy($record, $tenant->organization()?->id)->where('public_id', $invoice)->firstOrFail();
    }
}
