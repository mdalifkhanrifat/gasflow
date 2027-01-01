<?php

namespace App\Http\Requests\Tariffs;

use App\Http\Requests\TableRequest;

/**
 * The charges of a building (tariff.view there, checked by the controller),
 * the latest first day first.
 */
class ChargeRuleTableRequest extends TableRequest
{
    protected array $sortable = ['effective_from' => 'effective_from', 'charge_code' => 'charge_code', 'name' => 'name', 'status' => 'status'];

    protected ?string $defaultSort = '-effective_from';

    protected array $filterable = ['status' => 'status', 'calculation_type' => 'calculation_type'];

    protected array $searchable = ['charge_code', 'name'];
}
