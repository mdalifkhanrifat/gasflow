<?php

namespace App\Http\Requests\Metering;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a reading period to another status (reading_period.manage in its
 * building, checked by the controller). ManageReadingPeriods decides which
 * moves need a reason.
 */
class MoveReadingPeriodRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['collecting', 'review', 'approved', 'locked', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
