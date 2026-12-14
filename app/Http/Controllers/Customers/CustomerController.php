<?php

namespace App\Http\Controllers\Customers;

use App\Actions\Customers\ManageCustomers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\CustomerTableRequest;
use App\Http\Requests\Customers\SaveCustomerRequest;
use App\Http\Resources\Customers\CustomerResource;
use App\Models\Customers\Customer;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The customers of the context organization; another organization's customer
 * is not found. Scoped by the application, not only by row-level security.
 */
class CustomerController extends Controller
{
    public function index(CustomerTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return CustomerResource::collection($request->paginate(Customer::query()->ofOrganization($organization->id)));
    }

    public function store(SaveCustomerRequest $request, TenantContext $tenant, ManageCustomers $customers): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return (new CustomerResource($customers->create($organization, $request->validated())))->response()->setStatusCode(201);
    }

    public function update(SaveCustomerRequest $request, string $customer, TenantContext $tenant, ManageCustomers $customers): CustomerResource
    {
        return new CustomerResource($customers->update(Customer::inContext($customer, $tenant), $request->validated()));
    }

    /**
     * Hides the customer, into the recycle bin.
     */
    public function destroy(string $customer, TenantContext $tenant, ManageCustomers $customers): Response
    {
        Gate::authorize('manage', Customer::class);
        $customers->delete(Customer::inContext($customer, $tenant));

        return response()->noContent();
    }
}
