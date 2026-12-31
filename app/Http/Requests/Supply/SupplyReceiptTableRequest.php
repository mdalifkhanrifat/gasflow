<?php

namespace App\Http\Requests\Supply;

use App\Http\Requests\TableRequest;

/**
 * The gas supply receipts of a building (gas_supply.view there, checked by
 * the controller), newest first: searched by number, supplier and the
 * supplier's reference. Costs are no sort key: their order would show them.
 */
class SupplyReceiptTableRequest extends TableRequest
{
    protected array $sortable = ['supply_no' => 'supply_no', 'supply_date' => 'supply_date', 'quantity' => 'quantity', 'status' => 'status'];

    protected ?string $defaultSort = '-supply_date';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['supply_no', 'upstream_supplier_name', 'supplier_reference'];
}
