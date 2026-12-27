<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnReadings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Approves a submitted reading, or rejects it or sends it back with a reason
 * (meter_reading.approve).
 */
class DecideReadingRequest extends FormRequest
{
    use WorksOnReadings;

    protected function ability(): string
    {
        return 'approveReadings';
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['approved', 'rejected', 'correction_requested'])],
            'reason' => ['required_unless:decision,approved', 'nullable', 'string', 'max:500'],
        ];
    }
}
