import { readJson } from '@/api/client';
import { type Locale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/format';
import { dataOf, textIn, type Translated } from '../plans/plans';

// A SaaS invoice (V7.37) as the API gives it: a row of
// GET /api/v1/platform/saas-invoices (with its organization) or of
// GET /api/v1/saas-invoices (an owner's own buildings, without); one invoice
// and every platform write's answer also carry its payments.
export interface SaasPayment {
    id: number;
    status: string;
    amount: string;
    currency: string;
    method: string;
    provider_reference: string | null;
    paid_at: string | null;
    created_at: string;
}

export interface SaasInvoice {
    id: number;
    invoice_no: string;
    status: string;
    currency: string;
    subtotal: string;
    tax_total: string;
    total: string;
    // What its succeeded payments paid, and what it still owes.
    paid: string;
    due: string;
    issued_at: string;
    due_at: string | null;
    subscription: { id: number; status: string };
    building: { id: string; code: string; name: string; is_deleted: boolean };
    organization?: { id: string; code: string; name: string };
    plan: { code: string; name: Translated };
    version: { id: number; version_no: number; billing_interval: string };
    payments?: SaasPayment[];
}

export interface PaymentMethod {
    code: string;
    name: Translated;
    type: string;
}

export const invoiceEntity = 'saas_invoices';
export const paymentEntity = 'saas_payments';
export const platformInvoicesUrl = '/api/v1/platform/saas-invoices';

// The statuses that still take payments.
export const openStatuses = ['issued', 'partially_paid', 'overdue'];

export function isOpen(invoice: SaasInvoice): boolean {
    return openStatuses.includes(invoice.status);
}

// The statuses the platform may move an invoice to by hand: void while
// nothing is paid, overdue while something is owed (payments decide paid
// and partly paid). The status catalogue narrows them to the allowed moves.
export function invoiceMoves(invoice: SaasInvoice): string[] {
    return [
        ...(Number(invoice.paid) === 0 &&
        ['draft', 'issued', 'overdue'].includes(invoice.status)
            ? ['void']
            : []),
        ...(Number(invoice.due) > 0 &&
        ['issued', 'partially_paid'].includes(invoice.status)
            ? ['overdue']
            : []),
    ];
}

export function invoiceUrl(invoice: SaasInvoice, suffix = ''): string {
    return `${platformInvoicesUrl}/${invoice.id}${suffix}`;
}

export function invoiceOf(payload: unknown): SaasInvoice {
    return dataOf<SaasInvoice>(payload);
}

export function money(
    amount: string,
    invoice: SaasInvoice,
    locale: Locale,
): string {
    return formatMoney(Number(amount), locale, invoice.currency);
}

// "Northstar · Lake View" for the platform, the building alone for an owner.
export function billedTo(invoice: SaasInvoice): string {
    return [invoice.organization?.name, invoice.building.name]
        .filter(Boolean)
        .join(' · ');
}

export function planName(invoice: SaasInvoice, locale: Locale): string {
    return textIn(invoice.plan.name, locale);
}

let methods: Promise<PaymentMethod[]> | undefined;

// The payment methods a new payment may use, read once per page load.
export function paymentMethods(): Promise<PaymentMethod[]> {
    methods ??= readJson('/api/v1/payment-methods')
        .then((payload) => dataOf<PaymentMethod[]>(payload))
        .catch((error: unknown) => {
            methods = undefined;
            throw error;
        });
    return methods;
}
