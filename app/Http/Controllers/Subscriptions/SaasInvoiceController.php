<?php

namespace App\Http\Controllers\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\SaasInvoiceTableRequest;
use App\Http\Resources\Subscriptions\SaasInvoiceResource;
use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\SaasInvoice;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SaasInvoiceController extends Controller
{
    /**
     * The SaaS invoices of the buildings the context organization owns, for
     * its holder of subscription.view, with the same summary over all of
     * them. Scoped by the application, not only by row-level security.
     */
    public function index(SaasInvoiceTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organizationId = $this->organizationId($tenant);

        return SaasInvoiceResource::collection($request->paginate(SaasInvoice::ofOrganization($organizationId)))
            ->additional(['summary' => SaasInvoice::summaryOf(SaasInvoice::ofOrganization($organizationId))]);
    }

    /**
     * One invoice of an own building with its payments; a 404 for any other.
     */
    public function show(TenantContext $tenant, int $invoice): SaasInvoiceResource
    {
        Gate::authorize('viewAny', BuildingSubscription::class);

        return SaasInvoiceResource::make(
            SaasInvoice::ofOrganization($this->organizationId($tenant))->whereKey($invoice)->firstOrFail()->withPayments(),
        );
    }

    private function organizationId(TenantContext $tenant): int
    {
        return $tenant->organization()->id ?? throw new AuthorizationException;
    }
}
