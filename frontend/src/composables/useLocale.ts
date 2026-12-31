import { readonly, ref, watch } from 'vue';
import { readJson, writeJson } from '@/api/client';
import bangla from '@/locales/bn.json';
import english from '@/locales/en.json';

export const locales = ['bn', 'en'] as const;
export type Locale = (typeof locales)[number];
type MessageKey = keyof typeof english;

const dictionaries: Record<Locale, Record<MessageKey, string>> = {
    bn: bangla,
    en: english,
};
const locale = ref<Locale>('bn');
let selectionRevision = 0;
const storageKey = 'gasflow.locale';

watch(locale, (value) => {
    document.documentElement.lang = value;
});

function applyResponse(payload: unknown): void {
    if (
        typeof payload !== 'object' ||
        payload === null ||
        !('locale' in payload)
    ) {
        throw new Error('Invalid locale response');
    }

    const selected = locales.find((option) => option === payload.locale);
    if (!selected) {
        throw new Error('Unsupported locale received');
    }

    locale.value = selected;
    try {
        localStorage.setItem(storageKey, selected);
    } catch {
        // Only a start without a connection needs it.
    }
}

function storedLocale(): Locale | undefined {
    try {
        const stored = localStorage.getItem(storageKey);
        return locales.find((option) => option === stored);
    } catch {
        return undefined;
    }
}

export async function restoreLocale(): Promise<void> {
    const revision = selectionRevision;
    try {
        const payload = await readJson('/api/v1/locale');
        if (revision === selectionRevision) {
            applyResponse(payload);
        }
    } catch {
        // The last one used here, else the default, without the API.
        if (revision === selectionRevision) {
            locale.value = storedLocale() ?? locale.value;
        }
    }
}

async function setLocale(value: string): Promise<void> {
    selectionRevision++;
    applyResponse(await writeJson('/api/v1/locale', { locale: value }));
}

function t(key: MessageKey, language: Locale = locale.value): string {
    return dictionaries[language][key];
}

export function useLocale() {
    return { locale: readonly(locale), setLocale, t };
}

// The translate function, for helpers outside a component that word things.
export type Translate = typeof t;
