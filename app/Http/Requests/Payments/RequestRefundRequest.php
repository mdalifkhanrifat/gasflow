<?php

namespace App\Http\Requests\Payments;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Asks for money of a payment back (payment.record in its building, checked
 * by the controller); ManageRefunds compares it with what is left.
 */
class RequestRefundRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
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
