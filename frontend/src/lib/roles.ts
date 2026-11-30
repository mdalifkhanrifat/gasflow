import type { useLocale } from '@/composables/useLocale';

type Translate = ReturnType<typeof useLocale>['t'];

const known = [
    'platform.super_admin',
    'organization.admin',
    'organization.vendor_staff',
    'building.manager',
    'building.caretaker',
] as const;

// A role's name in the interface language; a role the dictionary does not
// know yet shows its code.
export function roleLabel(t: Translate, code: string): string {
    return (known as readonly string[]).includes(code)
        ? t(`roles.${code as (typeof known)[number]}`)
        : code;
}
