<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Applies or waives price differences (tariff.retro in their building,
 * checked by the controller). Each is sent with the amount the user saw.
 */
class SettlePriceDifferencesRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['apply', 'waive'])],
            'reason' => ['nullable', 'string', 'max:500', 'required_if:decision,waive'],
            'differences' => ['required', 'array', 'list', 'max:500'],
            'differences.*.line_id' => ['required', 'integer', 'min:1', 'distinct'],
            'differences.*.amount' => ['required', 'decimal:0,2', 'between:-999999999999,999999999999'],
        ];
    }

    /** @return 'apply'|'waive' */
    public function decision(): string
    {
        return $this->validated('decision') === 'waive' ? 'waive' : 'apply';
    }

    /** @return array<int, numeric-string> */
    public function amounts(): array
    {
        $amounts = [];
        /** @var array{line_id: int|string, amount: numeric-string|int|float} $difference */
        foreach ((array) $this->validated('differences') as $difference) {
            $amounts[(int) $difference['line_id']] = bcadd((string) $difference['amount'], '0', 2);
        }

        return $amounts;
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
