<?php

namespace App\Http\Requests\Buildings;

use App\Http\Requests\TableRequest;
use App\Models\Buildings\Building;

/**
 * The buildings of the context organization (building.view), by name:
 * searched by name, code and place, filtered by status and billing mode.
 */
class BuildingTableRequest extends TableRequest
{
    protected array $sortable = [
        'name' => 'name',
        'code' => 'code',
        'city' => 'city',
        'status' => 'status',
        'created_at' => 'created_at',
    ];

    protected ?string $defaultSort = 'name';

    protected array $filterable = ['status' => 'status', 'billing_mode' => 'billing_mode'];

    protected array $searchable = ['name', 'code', 'address', 'city', 'district'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Building::class) ?? false;
    }
}
