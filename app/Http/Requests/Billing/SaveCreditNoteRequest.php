<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A credit note on an issued invoice (billing.manage in its building, checked
 * by the controller); ManageCreditNotes compares it with what is due.
 */
class SaveCreditNoteRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /** @return numeric-string */
    public function amount(): string
    {
        $amount = $this->validated('amount');

        return bcadd(is_numeric($amount) ? (string) $amount : '0', '0', 2);
    }
}
