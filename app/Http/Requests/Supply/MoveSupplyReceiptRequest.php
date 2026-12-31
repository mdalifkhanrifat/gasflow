<?php

namespace App\Http\Requests\Supply;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a receipt to another status (gas_supply.record in its building,
 * checked by the controller). ManageSupplyReceipts decides which moves need
 * a reason.
 */
class MoveSupplyReceiptRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['recorded', 'verified', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
