<?php

namespace App\Http\Requests\Concerns;

use App\Enums\I18n\Locale;

/**
 * Rules for catalogue text given in every supported language
 * (`name: {"en": "...", "bn": "..."}`): English is the base text, the other
 * languages are optional and fall back to English (Models\Concerns\HasTranslations).
 */
trait ValidatesTranslations
{
    /**
     * @return array<string, list<string>>
     */
    protected function translationRules(string $field, int $max, bool $required): array
    {
        $rules = [$field => [$required ? 'required' : 'sometimes', 'array:'.implode(',', array_column(Locale::cases(), 'value'))]];

        foreach (Locale::cases() as $locale) {
            $rules["{$field}.{$locale->value}"] = [
                $required && $locale === Locale::English ? 'required' : 'nullable',
                'string',
                "max:{$max}",
            ];
        }

        return $rules;
    }
}
