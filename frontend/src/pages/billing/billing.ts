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
    vendor: string | null;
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
    // Whose gas it was, each since its first day on the line.
    suppliers?: { name: string; from: string }[];
    // What a back-dated rate changed on this earlier bill.
    corrects?: { invoice_no: string; starts_on: string; ends_on: string };
    // A monthly part of an installation agreement.
    installment?: {
        agreement_no: string;
        no: number;
        of: number;
        due_on: string;
    };
}

export interface Invoice extends Measured {
    id: string;
    billing_cycle_id: number;
    customer_id: number;
    starts_on: string;
    ends_on: string;
    invoice_no: string;
    vendor: string | null;
    currency: string;
    status: string;
    issued_at: string | null;
    due_at: string | null;
    // Only one bill alone has these: what credit notes took off, what was
    // paid and what is still due.
    lines?: InvoiceLine[];
    credited?: string;
    paid?: string;
    written_off?: string;
    due?: string;
    credit_notes?: CreditNote[];
    disputes?: Dispute[];
}

// What a bill shows on paper, and to a customer with a link to it.
export type PrintedInvoice = Omit<
    Invoice,
    'id' | 'billing_cycle_id' | 'customer_id' | 'credit_notes' | 'disputes'
>;

// Corrections of an issued bill (Phase 8C); in the lists of a building they
// name their bill. People are null to who may not see them.
type Person = { id: string; name: string } | null;
interface CorrectedInvoice {
    id: string;
    invoice_no: string;
    customer: string;
    flat: string | null;
}

export interface CreditNote {
    id: number;
    credit_note_no: string;
    invoice?: CorrectedInvoice;
    amount: string;
    reason: string;
    status: string;
    created_by: Person;
    created_at: string;
    approved_by: Person;
    approved_at: string | null;
}

export interface Dispute {
    id: number;
    dispute_no: string;
    invoice?: CorrectedInvoice;
    category: 'reading' | 'rate' | 'charge' | 'customer' | 'other';
    description: string;
    status: string;
    resolution: string | null;
    created_by: Person;
    created_at: string;
    resolved_at: string | null;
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
    bills: (Measured & { lines: InvoiceLine[] })[];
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
