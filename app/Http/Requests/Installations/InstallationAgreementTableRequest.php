<?php

namespace App\Http\Requests\Installations;

use App\Http\Requests\TableRequest;

/**
 * The installation agreements of a building (billing.view there, checked by
 * the controller), newest first; found by number or customer.
 */
class InstallationAgreementTableRequest extends TableRequest
{
    protected array $sortable = ['created_at' => 'created_at', 'start_date' => 'start_date', 'principal_amount' => 'principal_amount', 'status' => 'status'];

    protected ?string $defaultSort = '-created_at';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['agreement_no', 'customer_name_snapshot'];
}
