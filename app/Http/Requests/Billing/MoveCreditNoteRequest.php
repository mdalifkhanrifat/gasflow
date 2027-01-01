<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Decides a credit note (billing.manage in its building, checked by the
 * controller). BillingSteps asks for the permission and the reason.
 */
class MoveCreditNoteRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Applying one is the ledger's step (Phase 9).
            'status' => ['required', Rule::in(['approved', 'rejected', 'void'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
