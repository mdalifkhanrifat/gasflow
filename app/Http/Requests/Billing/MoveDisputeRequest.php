<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Looks into a dispute or ends it (billing.manage in its building, checked by
 * the controller). ManageDisputes asks for the answer.
 */
class MoveDisputeRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['investigating', 'resolved', 'rejected', 'closed'])],
            'resolution' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function resolution(): ?string
    {
        $resolution = $this->validated('resolution');

        return is_string($resolution) ? $resolution : null;
    }
}
