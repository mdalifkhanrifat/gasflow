const locales = { bn: 'bn-BD', en: 'en-IN' } as const;
type Locale = keyof typeof locales;

const numbers = {
    bn: new Intl.NumberFormat(locales.bn),
    en: new Intl.NumberFormat(locales.en),
};
const currency = {
    style: 'currency',
    currency: 'BDT',
    currencyDisplay: 'narrowSymbol',
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
} as const;
const amounts = {
    bn: new Intl.NumberFormat(locales.bn, currency),
    en: new Intl.NumberFormat(locales.en, currency),
};
const date = { day: 'numeric', month: 'short', timeZone: 'UTC' } as const;
const dates = {
    bn: new Intl.DateTimeFormat(locales.bn, date),
    en: new Intl.DateTimeFormat(locales.en, date),
};
const fullDates = {
    bn: new Intl.DateTimeFormat(locales.bn, { ...date, year: 'numeric' }),
    en: new Intl.DateTimeFormat(locales.en, { ...date, year: 'numeric' }),
};
const months = {
    bn: new Intl.DateTimeFormat(locales.bn, {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }),
    en: new Intl.DateTimeFormat(locales.en, {
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }),
};

export function formatNumber(value: number, locale: Locale): string {
    return numbers[locale].format(value);
}

export function formatMoney(value: number, locale: Locale): string {
    return amounts[locale].format(value);
}

export function formatDate(
    value: string,
    locale: Locale,
    includeYear = false,
): string {
    return (includeYear ? fullDates : dates)[locale].format(new Date(value));
}

export function formatMonth(value: string, locale: Locale): string {
    return months[locale].format(new Date(value + '-01'));
}

// Up to two initials for an avatar: "Rahim Uddin" -> "RU".
const relativeTimes = {
    bn: new Intl.RelativeTimeFormat(locales.bn, { numeric: 'auto' }),
    en: new Intl.RelativeTimeFormat(locales.en, { numeric: 'auto' }),
};
const relativeUnits: readonly [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60],
];

// "3 minutes ago", "2 hours ago"; under a minute "this minute".
export function formatRelativeTime(
    value: string,
    locale: Locale,
    now: number = Date.now(),
): string {
    const seconds = (new Date(value).getTime() - now) / 1000;
    for (const [unit, size] of relativeUnits) {
        if (Math.abs(seconds) >= size) {
            return relativeTimes[locale].format(
                Math.trunc(seconds / size),
                unit,
            );
        }
    }
    return relativeTimes[locale].format(0, 'minute');
}

export function initialsOf(name: string | null | undefined): string {
    return (name ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');
}
