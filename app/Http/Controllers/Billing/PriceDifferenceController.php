<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SettlePriceDifferences;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\SettlePriceDifferencesRequest;
use App\Http\Resources\Billing\PriceDifferenceResource;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Billing\PriceDifferences;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * What back-dated rates change on the issued bills of a building: those
 * nobody decided about and those that wait for the next bill (billing.view):
 * every vendor's for the building's owner, a vendor's own for itself. The
 * vendor's admin settles them together (tariff.retro).
 */
class PriceDifferenceController extends Controller
{
    public function index(string $building, TenantContext $tenant, PriceDifferences $differences): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);
        $invoices = Invoice::query()->readableIn($record, $tenant->organization()?->id);

        return PriceDifferenceResource::collection([
            ...$differences->open($record, clone $invoices), ...$differences->waiting($record, $invoices),
        ])->additional(['meta' => ['decides' => Gate::allows('manageBilling', $record) && Gate::allows('tariff.retro', $record)]]);
    }

    public function update(SettlePriceDifferencesRequest $request, string $building, TenantContext $tenant, SettlePriceDifferences $settle): JsonResponse
    {
        $record = Building::allowing('manageBilling', $building);
        Gate::authorize('tariff.retro', $record);
        $vendor = $tenant->organization() ?? throw new AuthorizationException;

        return new JsonResponse(['data' => $settle->settle($record, $vendor, $request->amounts(), $request->decision(), $request->reason())]);
    }
}
