<?php

namespace App\Http\Requests\Payments;

use App\Http\Requests\TableRequest;

/**
 * The payments of a building (billing.view there, checked by the
 * controller), newest first; found by number or reference.
 */
class PaymentTableRequest extends TableRequest
{
    protected array $sortable = ['received_at' => 'received_at', 'payment_no' => 'payment_no', 'amount' => 'amount', 'status' => 'status'];

    protected ?string $defaultSort = '-received_at';

    protected array $filterable = ['status' => 'status', 'method' => 'method', 'customer' => 'customer_id'];

    protected array $searchable = ['payment_no', 'reference'];
}
