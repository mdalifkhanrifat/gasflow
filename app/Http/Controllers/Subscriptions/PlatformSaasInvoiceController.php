<?php

namespace App\Http\Controllers\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\PlatformSaasInvoiceTableRequest;
use App\Http\Resources\Subscriptions\SaasInvoiceResource;
use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\SaasInvoice;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class PlatformSaasInvoiceController extends Controller
{
    /**
     * Every SaaS invoice on the platform with its balance, building and
     * owner, and beside the page the whole platform's number of invoices per
     * status and what the open ones owe per currency; for
     * platform.subscription.view, without an organization context.
     */
    public function index(PlatformSaasInvoiceTableRequest $request): AnonymousResourceCollection
    {
        return SaasInvoiceResource::collection($request->paginate(SaasInvoice::forPlatform()))
            ->additional(['summary' => SaasInvoice::summaryOf(SaasInvoice::forPlatform())]);
    }

    /**
     * One invoice with its payments, oldest first; a 404 when the platform
     * cannot see it.
     */
    public function show(int $invoice): SaasInvoiceResource
    {
        Gate::authorize('viewPlatform', BuildingSubscription::class);

        return SaasInvoiceResource::make(SaasInvoice::listedForPlatform($invoice));
    }
}
