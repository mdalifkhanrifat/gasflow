<?php

namespace App\Http\Requests\Payments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Takes a payment back (payment.reverse in its building, checked by the
 * controller and BillingSteps).
 */
class ReversePaymentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Refunding one comes in Phase 9D.
            'status' => ['required', Rule::in(['reversed'])],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
