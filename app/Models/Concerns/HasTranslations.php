<?php

namespace App\Models\Concerns;

use App\Enums\I18n\Locale;
use Illuminate\Database\Eloquent\Model;

/**
 * Catalogue text in every supported language. English lives in the base
 * column, other languages in the `translations` jsonb column
 * (`{"bn": {"name": "..."}}`); a missing translation falls back to English.
 *
 * @mixin Model
 */
trait HasTranslations
{
    /**
     * The attribute in every supported language, keyed by locale code.
     *
     * @return array<string, string|null>
     */
    public function translated(string $attribute): array
    {
        $base = $this->getAttribute($attribute);
        $base = is_string($base) ? $base : null;
        /** @var array<string, array<string, mixed>> $translations */
        $translations = $this->getAttribute('translations') ?? [];

        $texts = [];
        foreach (Locale::cases() as $locale) {
            $text = $locale === Locale::English ? $base : ($translations[$locale->value][$attribute] ?? null);
            $texts[$locale->value] = is_string($text) && $text !== '' ? $text : $base;
        }

        return $texts;
    }

    /**
     * Sets the attribute from texts keyed by locale code: English into the
     * base column, the others into `translations` (an empty text removes it).
     *
     * @param  array<string, string|null>  $texts
     */
    public function setTranslated(string $attribute, array $texts): static
    {
        /** @var array<string, array<string, mixed>> $translations */
        $translations = $this->getAttribute('translations') ?? [];

        foreach (Locale::cases() as $locale) {
            if (! array_key_exists($locale->value, $texts)) {
                continue;
            }
            $text = $texts[$locale->value];
            if ($locale === Locale::English) {
                $this->setAttribute($attribute, $text);

                continue;
            }
            if ($text === null || $text === '') {
                unset($translations[$locale->value][$attribute]);
                if (($translations[$locale->value] ?? []) === []) {
                    unset($translations[$locale->value]);
                }
            } else {
                $translations[$locale->value][$attribute] = $text;
            }
        }

        // No translation left is the empty object the column takes, not an empty list.
        $this->setAttribute('translations', $translations === [] ? new \stdClass : $translations);

        return $this;
    }
}
