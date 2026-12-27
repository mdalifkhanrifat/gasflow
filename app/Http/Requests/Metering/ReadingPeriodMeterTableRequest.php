<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\TableRequest;

/**
 * The meters to read in a period (reading.view, checked by the controller),
 * by flat: searched by meter number and flat, filtered by how far the
 * reading is (missing, undecided, approved) and by meter type.
 */
class ReadingPeriodMeterTableRequest extends TableRequest
{
    protected array $sortable = ['flat' => 'meter_assignments.flat_code', 'meter_number' => 'meter_assignments.meter_number'];

    protected ?string $defaultSort = 'flat';

    protected array $filterable = ['state' => 'meter_assignments.reading_state', 'meter_type' => 'meter_assignments.meter_type'];

    protected array $searchable = ['meter_assignments.meter_number', 'meter_assignments.flat_code'];
}
