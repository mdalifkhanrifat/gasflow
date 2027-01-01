<?php

namespace App\Http\Requests\Installations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves an installation agreement to another status (billing.manage in its
 * building, checked by the controller). BillingSteps asks for the permission
 * and the reason.
 */
class MoveInstallationAgreementRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // It is completed by its last payment (Phase 9).
            'status' => ['required', Rule::in(['active', 'defaulted', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
