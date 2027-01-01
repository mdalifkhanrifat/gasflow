<?php

namespace App\Http\Requests\Payments;

use App\Http\Requests\TableRequest;

/**
 * The refunds of a building (billing.view there, checked by the controller),
 * newest first; found by number, which holds the payment's.
 */
class RefundTableRequest extends TableRequest
{
    protected array $sortable = ['created_at' => 'created_at', 'amount' => 'amount', 'status' => 'status'];

    protected ?string $defaultSort = '-created_at';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['refund_no'];
}
