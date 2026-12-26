<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\TableRequest;

/**
 * The meters of a building (meter.view there, checked by the controller), by
 * number: searched by number, serial number and the flat they sit in,
 * filtered by type and status.
 */
class MeterTableRequest extends TableRequest
{
    protected array $sortable = [
        'meter_number' => 'meters.meter_number',
        'meter_type' => 'meters.meter_type',
        'flat' => 'placement_flat.code',
        'installed_at' => 'meters.installed_at',
        'status' => 'meters.status',
        'created_at' => 'meters.created_at',
    ];

    protected ?string $defaultSort = 'meter_number';

    protected array $filterable = ['meter_type' => 'meters.meter_type', 'status' => 'meters.status'];

    protected array $searchable = ['meters.meter_number', 'meters.serial_number', 'placement_flat.code'];
}
