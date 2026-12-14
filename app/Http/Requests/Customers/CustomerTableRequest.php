<?php

namespace App\Http\Requests\Customers;

use App\Http\Requests\TableRequest;
use App\Models\Customers\Customer;

/**
 * The customers of the context organization (customer.view), by name:
 * searched by name, code, phone and e-mail, filtered by status.
 */
class CustomerTableRequest extends TableRequest
{
    protected array $sortable = [
        'full_name' => 'full_name',
        'customer_code' => 'customer_code',
        'status' => 'status',
        'created_at' => 'created_at',
    ];

    protected ?string $defaultSort = 'full_name';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['full_name', 'customer_code', 'phone', 'email'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Customer::class) ?? false;
    }
}
