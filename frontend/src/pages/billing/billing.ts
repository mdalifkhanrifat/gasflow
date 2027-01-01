import type { Locale } from '@/composables/useLocale';
import { formatDate, formatNumber } from '@/lib/format';
import { buildingsUrl } from '../buildings/buildings';

// The bills of a building (Phase 8B): a billing cycle is one month of them,
// made from an approved reading period. The lists say whether the user
// calculates (meta.manages) and decides (meta.decides); the server checks
// each again. Amounts and quantities are decimals in strings.
export interface BillingCycle {
    id: number;
    reading_period_id: number;
    year: number;
    month: number;
    starts_on: string;
    ends_on: string;
    due_on: string;
    status: string;
    calculated_at: string | null;
    invoices: number;
    total: string;
}

interface Measured {
    customer: string;
    flat: string | null;
    meter_number: string | null;
    unit: string | null;
    previous_reading: string | null;
    current_reading: string | null;
    consumption: string | null;
    total: string;
}

export interface InvoiceLine {
    type: string;
    description: string;
    from: string | null;
    to: string | null;
    quantity: string;
    unit: string | null;
    rate: string;
    total: string;
}

export interface Invoice extends Measured {
    id: string;
    billing_cycle_id: number;
    starts_on: string;
    ends_on: string;
    invoice_no: string;
    vendor: string | null;
    currency: string;
    status: string;
    issued_at: string | null;
    due_at: string | null;
    lines?: InvoiceLine[];
}

// A meter that gets no bill, and why.
export interface Unbilled {
    meter_number: string;
    flat: string | null;
    reason:
        | 'building_meter'
        | 'empty_flat'
        | 'not_linked'
        | 'not_read'
        | 'no_closing_reading'
        | 'no_rate'
        | 'other_unit'
        | 'not_supplied'
        | 'nothing_used';
    consumption: string | null;
}

// What would be billed now for a reading period; nothing is written.
export interface BillPreview {
    blocker:
        | 'period_not_approved'
        | 'no_schedule'
        | 'billing_off'
        | 'other_days'
        | 'not_supplied'
        | null;
    due_on: string | null;
    total: string;
    bills: Measured[];
    unbilled: Unbilled[];
}

export const cyclesUrl = (building: string): string =>
    `${buildingsUrl}/${building}/billing-cycles`;
export const invoicesUrl = (building: string): string =>
    `${buildingsUrl}/${building}/invoices`;
export const previewUrl = (building: string, period: number | string): string =>
    `${buildingsUrl}/${building}/reading-periods/${period}/bill-preview`;

// "12.5 m³"; gas is measured in m³ only.
export function amountUsed(
    value: string | null,
    unit: string | null,
    locale: Locale,
): string {
    return value === null
        ? '–'
        : [formatNumber(Number(value), locale), unit === 'm3' ? 'm³' : unit]
              .filter(Boolean)
              .join(' ');
}

export const dayRange = (from: string, to: string, locale: Locale): string =>
    [from, to].map((day) => formatDate(day, locale, true)).join(' – ');
