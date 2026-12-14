<?php

namespace App\Http\Requests\Buildings;

use App\Http\Requests\TableRequest;

/**
 * The flats of a building (flat.view there, checked by the controller), by
 * code: searched by code and floor, filtered by status.
 */
class FlatTableRequest extends TableRequest
{
    protected array $sortable = [
        'code' => 'code',
        'floor_label' => 'floor_label',
        'area_sqft' => 'area_sqft',
        'status' => 'status',
        'created_at' => 'created_at',
    ];

    protected ?string $defaultSort = 'code';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['code', 'floor_label'];
}
