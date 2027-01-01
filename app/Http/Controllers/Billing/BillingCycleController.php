<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CalculateBills;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\BillingCycleTableRequest;
use App\Http\Requests\Billing\StartBillingRequest;
use App\Http\Resources\Billing\BillingCycleResource;
use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The billing cycles of one building in which its gas vendors bill, newest
 * first (billing.view), and whether the user calculates them (meta.manages)
 * and approves them (meta.decides).
 * Starting one drafts its bills and answers with how many.
 */
class BillingCycleController extends Controller
{
    public function index(BillingCycleTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);

        return BillingCycleResource::collection($request->paginate(
            $record->billingCycles()->withBills($record, $tenant->organization()?->id)->getQuery(),
        ))->additional(['meta' => $this->abilities($record)]);
    }

    public function show(string $building, int $cycle, TenantContext $tenant): BillingCycleResource
    {
        $record = Building::allowing('viewBilling', $building);

        return (new BillingCycleResource($record->billingCycles()->withBills($record, $tenant->organization()?->id)->findOrFail($cycle)))
            ->additional(['meta' => $this->abilities($record)]);
    }

    public function store(StartBillingRequest $request, TenantContext $tenant, CalculateBills $bills): JsonResponse
    {
        $record = $request->building();
        $vendor = $tenant->organization() ?? throw new AuthorizationException;
        $outcome = $bills->start($record, $request->period(), $vendor);

        return (new BillingCycleResource($record->billingCycles()->withBills($record, $vendor->id)->findOrFail($outcome['cycle']->id)))
            ->additional(['meta' => ['drafted' => $outcome['drafted'], 'voided' => $outcome['voided']]])
            ->response()->setStatusCode(201);
    }

    /** @return array{manages: bool, decides: bool} */
    private function abilities(Building $building): array
    {
        return ['manages' => Gate::allows('manageBilling', $building), 'decides' => Gate::allows('decideBilling', $building)];
    }
}
