<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ValidatesTranslations;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new SaaS plan, as a draft (platform.catalogue.manage): a fixed code,
 * a name and description in every language, the features on by default.
 */
class CreatePlanRequest extends FormRequest
{
    use ValidatesTranslations;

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
            'code' => ['required', 'string', 'regex:/^[A-Z][A-Z0-9_]{1,39}$/', Rule::unique('saas_plans', 'code')],
            ...$this->translationRules('name', 120, required: true),
            ...$this->translationRules('description', 1000, required: false),
            'features' => ['sometimes', 'array'],
            'features.*' => ['string', 'distinct', Rule::exists('feature_catalog', 'feature_code')->where('is_deleted', false)],
        ];
    }
}
