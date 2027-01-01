<?php

namespace App\Http\Requests\Tariffs;

use App\Http\Requests\TableRequest;

/**
 * The gas rates of a building (tariff.view there, checked by the controller),
 * the latest first day first.
 */
class TariffTableRequest extends TableRequest
{
    protected array $sortable = ['effective_from' => 'effective_from', 'rate' => 'rate', 'version_no' => 'version_no', 'status' => 'status'];

    protected ?string $defaultSort = '-effective_from';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['name', 'approval_reference'];
}
