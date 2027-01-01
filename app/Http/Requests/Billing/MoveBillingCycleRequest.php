<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a billing cycle to another status (billing.manage in its building,
 * checked by the controller). MoveBills decides which moves need a reason.
 */
class MoveBillingCycleRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Calculating is the system's own step.
            'status' => ['required', Rule::in(['review', 'approved', 'issued', 'locked', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
