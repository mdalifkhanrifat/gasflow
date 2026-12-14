<?php

namespace App\Http\Controllers\Customers;

use App\Actions\Customers\ManageCustomers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\UpdateCustomerStatusRequest;
use App\Http\Resources\Customers\CustomerResource;
use App\Models\Customers\Customer;
use App\Services\Tenancy\TenantContext;

class CustomerStatusController extends Controller
{
    /**
     * Makes a customer active or inactive, or blocks them (customer.manage).
     */
    public function update(UpdateCustomerStatusRequest $request, string $customer, TenantContext $tenant, ManageCustomers $customers): CustomerResource
    {
        return new CustomerResource(
            $customers->moveTo(Customer::inContext($customer, $tenant), $request->string('status')->toString()),
        );
    }
}
