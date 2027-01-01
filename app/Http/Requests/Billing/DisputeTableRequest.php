<?php

namespace App\Http\Requests\Billing;

use App\Http\Requests\TableRequest;

/**
 * The disputes of a building (billing.view there, checked by the
 * controller), newest first; found by number, which holds the invoice's.
 */
class DisputeTableRequest extends TableRequest
{
    protected array $sortable = ['created_at' => 'created_at', 'status' => 'status'];

    protected ?string $defaultSort = '-created_at';

    protected array $filterable = ['status' => 'status', 'category' => 'category'];

    protected array $searchable = ['dispute_no', 'description'];
}
