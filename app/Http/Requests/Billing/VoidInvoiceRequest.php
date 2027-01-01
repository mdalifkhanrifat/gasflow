<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Voids an invoice before it is issued (billing.manage in its building,
 * checked by the controller, and invoice.void); MoveBills asks for the reason.
 */
class VoidInvoiceRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Approved and issued with its whole cycle only.
            'status' => ['required', Rule::in(['void'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
