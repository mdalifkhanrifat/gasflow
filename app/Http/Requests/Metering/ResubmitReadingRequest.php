<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnReadings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Submits a returned reading again (reading.submit). Without a time or note
 * it keeps the one it had.
 */
class ResubmitReadingRequest extends FormRequest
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
        return [...$this->takenRules(), 'note' => ['nullable', 'string', 'max:500']];
    }
}
