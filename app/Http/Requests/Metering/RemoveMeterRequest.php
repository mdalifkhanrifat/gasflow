<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnMeter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Removes a meter for good.
 */
class RemoveMeterRequest extends FormRequest
{
    use WorksOnMeter;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['removed_on' => $this->dayRules(), ...$this->closingRules()];
    }
}
