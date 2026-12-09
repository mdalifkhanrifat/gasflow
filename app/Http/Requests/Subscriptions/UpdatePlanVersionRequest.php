<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ValidatesPlanVersionTerms;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Changes a draft version (platform.catalogue.manage): price, currency,
 * trial days, first day, and features on or off with their limit
 * (`features: [{"feature": "module.billing", "enabled": true, "limit": null}]`).
 */
class UpdatePlanVersionRequest extends FormRequest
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
            ...$this->planVersionTermRules(),
            'effective_from' => ['sometimes', 'date_format:Y-m-d'],
            'features' => ['sometimes', 'array'],
            'features.*.feature' => ['required', 'string', 'distinct', Rule::exists('feature_catalog', 'feature_code')->where('is_deleted', false)],
            'features.*.enabled' => ['required', 'boolean'],
            'features.*.limit' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * The changes, without terms sent empty.
     *
     * @return array{price?: string|int|float, currency?: string, trial_days?: int, effective_from?: string, features?: list<array{feature: string, enabled: bool, limit?: int|null}>}
     */
    public function changes(): array
    {
        /** @var array{price?: string|int|float, currency?: string, trial_days?: int, effective_from?: string, features?: list<array{feature: string, enabled: bool, limit?: int|null}>} */
        return array_filter($this->validated(), fn (mixed $value): bool => $value !== null);
    }
}
