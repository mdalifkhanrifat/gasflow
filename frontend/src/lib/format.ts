const locales = { bn: 'bn-BD', en: 'en-IN' } as const;
type Locale = keyof typeof locales;

const numbers = {
    bn: new Intl.NumberFormat(locales.bn),
    en: new Intl.NumberFormat(locales.en),
};
// One formatter per language and currency, made on first use.
const amounts = new Map<string, Intl.NumberFormat>();

function amountFormat(locale: Locale, currency: string): Intl.NumberFormat {
    const key = `${locale}:${currency}`;
    let format = amounts.get(key);
    if (!format) {
        format = new Intl.NumberFormat(locales[locale], {
            style: 'currency',
            currency,
            currencyDisplay: 'narrowSymbol',
            // ৳907.50, but ৳900.
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
            trailingZeroDisplay: 'stripIfInteger',
        });
        amounts.set(key, format);
    }
    return format;
}
const date = { day: 'numeric', month: 'short', timeZone: 'UTC' } as const;
const dates = {
    bn: new Intl.DateTimeFormat(locales.bn, date),
    en: new Intl.DateTimeFormat(locales.en, date),
};
const fullDates = {
    bn: new Intl.DateTimeFormat(locales.bn, { ...date, year: 'numeric' }),
    en: new Intl.DateTimeFormat(locales.en, { ...date, year: 'numeric' }),
};
// A moment with its time of day, on the reader's own clock.
const moments = {
    bn: new Intl.DateTimeFormat(locales.bn, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }),
    en: new Intl.DateTimeFormat(locales.en, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }),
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

// At most three decimals, unless a finer value needs `decimals` of them.
export function formatNumber(
    value: number,
    locale: Locale,
    decimals?: number,
): string {
    return decimals === undefined
        ? numbers[locale].format(value)
        : new Intl.NumberFormat(locales[locale], {
              maximumFractionDigits: decimals,
          }).format(value);
}

// An amount in its currency (ISO 4217), taka unless another is given.
export function formatMoney(
    value: number,
    locale: Locale,
    currency = 'BDT',
): string {
    return amountFormat(locale, currency).format(value);
}

export function formatDate(
    value: string,
    locale: Locale,
    includeYear = false,
): string {
    return (includeYear ? fullDates : dates)[locale].format(new Date(value));
}

export function formatDateTime(value: string, locale: Locale): string {
    return moments[locale].format(new Date(value));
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
