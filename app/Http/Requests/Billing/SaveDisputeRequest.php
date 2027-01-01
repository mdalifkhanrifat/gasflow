<?php

namespace App\Http\Requests\Billing;

use App\Models\Billing\BillingDispute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the customer of an issued invoice objects to (billing.manage in its
 * building, checked by the controller).
 */
class SaveDisputeRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'category' => ['required', Rule::in(BillingDispute::CATEGORIES)],
            'description' => ['required', 'string', 'max:2000'],
        ];
    }
}
