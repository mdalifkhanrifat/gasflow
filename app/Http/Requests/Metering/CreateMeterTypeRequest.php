<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\ValidatesTranslations;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new meter type (platform.catalogue.manage): a fixed code in lower case,
 * a name and description in every language.
 */
class CreateMeterTypeRequest extends FormRequest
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
            // A deleted type keeps its code, so it is taken too.
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/', Rule::unique('meter_type_catalog', 'code')],
            ...$this->translationRules('name', 100, required: true),
            ...$this->translationRules('description', 1000, required: false),
        ];
    }
}
