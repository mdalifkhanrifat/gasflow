<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnReadings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Submits the reading of a meter for a period (reading.submit), taken now
 * unless it says when. The key is the client's own, so sending it again after
 * a lost answer makes no second reading.
 */
class SubmitReadingRequest extends FormRequest
{
    use WorksOnReadings;

    protected function ability(): string
    {
        return 'submitReadings';
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'meter_id' => ['required', 'integer'],
            ...$this->takenRules(),
            'note' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
