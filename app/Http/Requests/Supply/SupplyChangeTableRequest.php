<?php

namespace App\Http\Requests\Supply;

use App\Http\Requests\TableRequest;

/**
 * The supply changes of a building (gas_supply.view there, checked by the
 * controller), newest first.
 */
class SupplyChangeTableRequest extends TableRequest
{
    protected array $sortable = ['effective_on' => 'effective_on', 'status' => 'status'];

    protected ?string $defaultSort = '-effective_on';

    protected array $filterable = ['status' => 'status'];
}
