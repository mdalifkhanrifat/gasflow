<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\ValidatesTranslations;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A meter type's name and description in every language
 * (platform.catalogue.manage); the code never changes.
 */
class UpdateMeterTypeRequest extends FormRequest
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
            ...$this->translationRules('name', 100, required: true),
            ...$this->translationRules('description', 1000, required: false),
        ];
    }
}
