<?php

namespace App\Http\Requests\Concerns;

/**
 * The terms of a draft plan version, shared by opening and revising one:
 * price (two decimals), currency (ISO 4217 code) and trial days.
 */
trait ValidatesPlanVersionTerms
{
    /**
     * @return array<string, list<string>>
     */
    protected function planVersionTermRules(): array
    {
        return [
            'price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99'],
            'currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'trial_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
        ];
    }
}
