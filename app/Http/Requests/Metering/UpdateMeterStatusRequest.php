<?php

namespace App\Http\Requests\Metering;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a meter to another status (meter.manage in its building, checked by
 * the controller). Removed and replaced have their own endpoints, which
 * record the event.
 */
class UpdateMeterStatusRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['active', 'inactive', 'faulty'])]];
    }
}
