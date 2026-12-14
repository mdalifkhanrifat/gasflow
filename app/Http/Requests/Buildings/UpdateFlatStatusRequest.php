<?php

namespace App\Http\Requests\Buildings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a flat to another status (flat.manage in its building, checked by
 * the controller).
 */
class UpdateFlatStatusRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['active', 'inactive', 'under_maintenance'])]];
    }
}
