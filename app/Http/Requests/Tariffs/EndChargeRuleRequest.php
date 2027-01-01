<?php

namespace App\Http\Requests\Tariffs;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The last day a charge is billed, or null for none (tariff.approve in its
 * building, checked by the controller).
 */
class EndChargeRuleRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['effective_to' => ['present', 'nullable', 'date_format:Y-m-d', 'before:2100-01-01']];
    }
}
