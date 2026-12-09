<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ValidatesPlanVersionTerms;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new draft version of a plan (platform.catalogue.manage, D75-5): its
 * interval and first day; what it copies (`template`, a version id, or by
 * default the latest version of the interval); price, currency and trial
 * days default to the copied version's.
 */
class CreatePlanVersionRequest extends FormRequest
{
    use ValidatesPlanVersionTerms;

    public function authorize(): bool
    {
        return $this->user()?->can('platform.catalogue.manage') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'billing_interval' => ['required', Rule::in(['monthly', 'yearly'])],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'copy_from' => ['nullable', 'regex:/^(template|[1-9][0-9]*)$/'],
            ...$this->planVersionTermRules(),
        ];
    }
}
