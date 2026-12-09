<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ValidatesTranslations;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A plan's name and description in every language (platform.catalogue.manage);
 * the code never changes.
 */
class UpdatePlanRequest extends FormRequest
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
            ...$this->translationRules('name', 120, required: true),
            ...$this->translationRules('description', 1000, required: false),
        ];
    }
}
