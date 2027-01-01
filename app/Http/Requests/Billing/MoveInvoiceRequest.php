<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Voids an invoice before it is issued (invoice.void), or writes off what is
 * due on an issued one (invoice.write_off); billing.manage in its building is
 * checked by the controller; MoveBills asks for the reason.
 */
class MoveInvoiceRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Approved and issued with its whole cycle only.
            'status' => ['required', Rule::in(['void', 'written_off'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
