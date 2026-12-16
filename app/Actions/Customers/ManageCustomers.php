<?php

namespace App\Actions\Customers;

use App\Models\Customers\Customer;
use App\Models\Organizations\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and deletes the customers of an organization
 * (customer.manage; D81). The database holds the same rules (permission,
 * unique code, a current occupancy keeps the customer); the checks here
 * answer with field errors in the user's language.
 */
final class ManageCustomers
{
    /**
     * @param  array<string, mixed>  $details  validated by SaveCustomerRequest
     */
    public function create(Organization $organization, array $details): Customer
    {
        $customer = new Customer;
        $customer->forceFill([...$details, 'tenant_organization_id' => $organization->id])->save();

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $details  validated by SaveCustomerRequest
     */
    public function update(Customer $customer, array $details): Customer
    {
        $customer->forceFill($details)->save();

        return $customer;
    }

    public function moveTo(Customer $customer, string $status): Customer
    {
        return $customer->transitionTo($status);
    }

    /**
     * @throws ValidationException while the customer has a current or coming occupancy (not a cancelled one)
     */
    public function delete(Customer $customer): void
    {
        if (DB::table('flat_occupancies')->where('customer_id', $customer->id)->where('is_deleted', false)
            ->whereIn('status', ['active', 'ended'])
            ->whereRaw('(valid_to is null or valid_to >= current_date)')->exists()) {
            throw ValidationException::withMessages(['customer' => __('customers.has_occupancy')]);
        }

        $customer->delete();
    }
}
