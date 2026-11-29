<?php

namespace App\Http\Requests\Tenancy;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The building to work in, by its public id; null for all of the
 * organization's buildings.
 */
class ChooseBuildingRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['building' => ['present', 'nullable', 'string', 'size:26']];
    }
}
