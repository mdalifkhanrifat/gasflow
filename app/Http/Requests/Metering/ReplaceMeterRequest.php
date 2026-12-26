<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnMeter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Puts a new meter in the place of this one, from the day it was replaced.
 */
class ReplaceMeterRequest extends FormRequest
{
    use WorksOnMeter;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'replaced_on' => $this->dayRules(),
            ...$this->closingRules(),
            'meter' => ['required', 'array'],
            ...$this->meterRules($this->building(), prefix: 'meter.'),
        ];
    }
}
