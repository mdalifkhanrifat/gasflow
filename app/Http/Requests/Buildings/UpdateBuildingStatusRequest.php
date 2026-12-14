<?php

namespace App\Http\Requests\Buildings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a building to another status (building.update, checked on the
 * building by the controller). Nothing goes back to draft.
 */
class UpdateBuildingStatusRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['active', 'suspended', 'archived'])]];
    }
}
