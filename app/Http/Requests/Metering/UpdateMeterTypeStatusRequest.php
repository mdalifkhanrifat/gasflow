<?php

namespace App\Http\Requests\Metering;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Switches a meter type on or off (platform.catalogue.manage).
 */
class UpdateMeterTypeStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform.catalogue.manage') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['active', 'inactive'])]];
    }
}
