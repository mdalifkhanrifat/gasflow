<?php

namespace App\Http\Requests\Billing;

use App\Http\Requests\TableRequest;

/**
 * The billing cycles of a building (billing.view there, checked by the
 * controller), newest first, filtered by status.
 */
class BillingCycleTableRequest extends TableRequest
{
    protected array $sortable = ['starts_on' => 'starts_on', 'status' => 'status'];

    protected ?string $defaultSort = '-starts_on';

    protected array $filterable = ['status' => 'status'];
}
