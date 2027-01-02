<?php

namespace App\Http\Controllers\Payments;

use App\Actions\Payments\SetUpGateway;
use App\Enums\Payments\GatewayProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\UpdatePaymentGatewayRequest;
use App\Http\Resources\Payments\PaymentGatewayResource;
use App\Models\Payments\IntegrationProvider;
use App\Models\Payments\PaymentGateway;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The accounts of the request's organization that take online payments, one
 * per provider the platform offers (payment_gateway.manage).
 */
class PaymentGatewayController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('payment_gateway.manage');
        $organization = $this->tenant->organization() ?? throw new AuthorizationException;

        return PaymentGatewayResource::collection(IntegrationProvider::forPayments()->map(
            fn (IntegrationProvider $provider): PaymentGatewayResource => new PaymentGatewayResource($provider, PaymentGateway::accountOf($organization->id, $provider->gateway())),
        ));
    }

    public function update(UpdatePaymentGatewayRequest $request, GatewayProvider $provider, SetUpGateway $setUp): PaymentGatewayResource
    {
        $organization = $this->tenant->organization() ?? throw new AuthorizationException;
        $offered = IntegrationProvider::forPayments()->firstWhere('code', $provider->value) ?? abort(404);
        /** @var array{identifier: string, active: bool, secrets?: array<string, string>|null} $account */
        $account = $request->validated();

        return new PaymentGatewayResource($offered, $setUp->handle($organization, $provider, $account));
    }
}
