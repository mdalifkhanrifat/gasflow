<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Forgoes a price difference that waits for the next bill (tariff.retro in
 * its building, checked by the controller). Its other steps are the bills'.
 */
class WaivePriceDifferenceRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['waived'])],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
