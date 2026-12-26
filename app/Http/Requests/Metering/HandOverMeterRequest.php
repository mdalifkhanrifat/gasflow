<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnMeter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Bills a meter to an occupancy of its flat from the day it was handed over,
 * with the one reading of that day. A faulty meter needs it too: the next
 * occupant starts from it.
 */
class HandOverMeterRequest extends FormRequest
{
    use WorksOnMeter;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'occupancy_id' => ['required', 'integer'],
            'handed_over_on' => $this->dayRules(),
            'reading' => ['required', ...$this->readingRules()],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
