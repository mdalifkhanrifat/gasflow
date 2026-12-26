<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnMeter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Takes a meter out of its place on its last day there.
 */
class EndMeterAssignmentRequest extends FormRequest
{
    use WorksOnMeter;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['valid_to' => $this->dayRules(), ...$this->closingRules()];
    }
}
