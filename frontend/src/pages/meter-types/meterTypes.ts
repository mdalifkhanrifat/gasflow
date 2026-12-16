import type { Locale } from '@/composables/useLocale';

// A meter type as GET /api/v1/meter-types lists it (Phase 7B, D80): text in
// every supported language, English filling in for a missing one. A
// retained type (main) is never switched off.
export interface MeterType {
    code: string;
    name: Record<Locale, string | null>;
    description: Record<Locale, string | null>;
    status: 'active' | 'inactive';
    is_active: boolean;
    is_retained: boolean;
}

export const meterTypesUrl = '/api/v1/meter-types';

// What the API takes for a text in every language: English as typed, another
// language left empty (or the same as English) falls back to English.
export function translatedFrom(
    values: Record<string, string>,
    field: 'name' | 'description',
): Record<Locale, string | null> {
    const english = values[`${field}.en`] || null;
    const bangla = values[`${field}.bn`] || null;
    return { en: english, bn: bangla === english ? null : bangla };
}
