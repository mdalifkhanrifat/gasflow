<?php

namespace App\Http\Requests\Concerns;

use App\Models\Buildings\Building;
use App\Models\Metering\Meter;
use Illuminate\Validation\Rule;

/**
 * The details of a meter, for every request that adds or changes one. The
 * number is unique in the building, deleted meters included: a restored one
 * needs it back.
 */
trait DescribesMeter
{
    /**
     * @return array<string, list<mixed>>
     */
    protected function meterRules(Building $building, ?int $meterId = null, string $prefix = ''): array
    {
        return [
            $prefix.'meter_number' => ['required', 'string', 'max:100',
                Rule::unique('meters', 'meter_number')->where('building_id', $building->id)->ignore($meterId)],
            $prefix.'serial_number' => ['nullable', 'string', 'max:100'],
            $prefix.'measurement_unit' => ['required', Rule::in(Meter::UNITS)],
            $prefix.'meter_factor' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:9999999'],
            $prefix.'initial_reading' => [...$this->readingRules(), 'required'],
            $prefix.'rollover_max' => ['nullable', 'numeric', 'decimal:0,6', 'max:9999999999999', 'gt:'.$prefix.'initial_reading'],
        ];
    }

    /**
     * @return list<string>
     */
    protected function readingRules(): array
    {
        return ['numeric', 'decimal:0,6', 'min:0', 'max:9999999999999'];
    }
}
