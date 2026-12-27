<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\TableRequest;

/**
 * The reading periods of a building (reading.view there, checked by the
 * controller), newest first, filtered by status.
 */
class ReadingPeriodTableRequest extends TableRequest
{
    protected array $sortable = ['starts_on' => 'starts_on', 'status' => 'status'];

    protected ?string $defaultSort = '-starts_on';

    protected array $filterable = ['status' => 'status'];
}
