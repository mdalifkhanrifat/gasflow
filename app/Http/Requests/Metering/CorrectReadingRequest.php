<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnReadings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Replaces a wrong approved reading, with a reason (meter_reading.revise).
 * Without a time the new one has that of the wrong one.
 */
class CorrectReadingRequest extends FormRequest
{
    use WorksOnReadings;

    protected function ability(): string
    {
        return 'reviseReadings';
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            ...$this->takenRules(),
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
