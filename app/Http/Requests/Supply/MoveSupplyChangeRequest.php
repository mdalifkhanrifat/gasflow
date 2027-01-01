<?php

namespace App\Http\Requests\Supply;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Verifies or cancels a supply change, checked by the controller.
 * ManageSupplyChanges decides which moves need a reason.
 */
class MoveSupplyChangeRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['verified', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
