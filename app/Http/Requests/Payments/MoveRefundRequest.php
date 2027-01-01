<?php

namespace App\Http\Requests\Payments;

use App\Actions\Payments\ManageRefunds;
use App\Models\Payments\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Decides a refund, or says how it was given (payment.refund in its building,
 * checked by ManageRefunds, which asks for the reason of a rejection).
 *
 * @phpstan-import-type Given from ManageRefunds
 */
class MoveRefundRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['approved', 'rejected', 'completed'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'method' => ['required_if:status,completed', 'string', Rule::in(PaymentMethod::usable()->pluck('code')->all())],
            'reference' => ['nullable', 'string', 'max:180'],
            'given_on' => ['required_if:status,completed', 'date_format:Y-m-d'],
        ];
    }

    /** @return Given|null null when it is only decided */
    public function given(): ?array
    {
        return $this->validated('status') !== 'completed' ? null : [
            'method' => $this->string('method')->toString(),
            'reference' => $this->string('reference')->trim()->toString() ?: null,
            'given_on' => $this->string('given_on')->toString(),
        ];
    }
}
