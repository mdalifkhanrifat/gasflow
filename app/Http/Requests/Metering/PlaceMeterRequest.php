<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnMeter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Places a meter in a flat of its building, or without one as a meter of the
 * building itself. A main meter measures the building, so it takes no flat.
 */
class PlaceMeterRequest extends FormRequest
{
    use WorksOnMeter;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'flat_id' => $this->meter()->meter_type === 'main' ? ['prohibited'] : ['nullable', 'integer'],
            'valid_from' => $this->dayRules(),
            'opening_reading' => ['required', ...$this->readingRules()],
        ];
    }
}
