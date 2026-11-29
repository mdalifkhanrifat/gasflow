<?php

namespace App\Http\Requests\Tenancy;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The organization to work in, by its public id.
 */
class ChooseOrganizationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['organization' => ['required', 'string', 'size:26']];
    }
}
