import { writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { Locale, useLocale } from '@/composables/useLocale';
import { formatMoney, formatNumber } from '@/lib/format';
import { buildingsUrl } from '../buildings/buildings';

// What a back-dated gas rate changes on issued bills (Phase 8C-3). The server
// works out every amount; `outcome` is what applying would do.
type T = ReturnType<typeof useLocale>['t'];

export interface PriceDifference {
    // Null while nobody has decided.
    id: number | null;
    line_id: number;
    status: 'open' | 'pending';
    outcome: 'next_bill' | 'tenant_left' | 'credit' | 'above_due';
    invoice: {
        id: string;
        invoice_no: string;
        customer: string;
        flat: string | null;
    };
    starts_on: string;
    ends_on: string;
    // The gas as billed and at the rates its days have now; the rate may have
    // changed for some of them only.
    billed: string;
    recalculated: string;
    // What percentage charges change with it.
    charges: string;
    // Gas and the percentage charges that follow it; below zero: less.
    amount: string;
    // The approved bill it is on, not issued yet.
    on_invoice: string | null;
}

// The server takes this many in one go.
const atOnce = 500;

export const differencesUrl = (building: string): string =>
    `${buildingsUrl}/${building}/price-differences`;

// Of the differences above or below zero.
export const sumOf = (rows: readonly PriceDifference[], sign: 1 | -1): number =>
    Math.abs(
        rows.reduce(
            (sum, { amount }) => sum + Math.max(0, sign * Number(amount)),
            0,
        ),
    );

// "3 issued bills change: ৳840 more, ৳0 less."
export const summary = (
    t: T,
    locale: Locale,
    rows: readonly PriceDifference[],
): string =>
    t('difference.summary')
        .replace(
            '{bills}',
            formatNumber(
                new Set(rows.map(({ invoice }) => invoice.id)).size,
                locale,
            ),
        )
        .replace('{more}', formatMoney(sumOf(rows, 1), locale))
        .replace('{less}', formatMoney(sumOf(rows, -1), locale));

// Each goes with the amount the user saw; the server refuses another one.
export async function settle(
    building: string,
    rows: readonly PriceDifference[],
    decision: 'apply' | 'waive',
    reason?: string,
): Promise<void> {
    for (let start = 0; start < rows.length; start += atOnce) {
        await writeJson(differencesUrl(building), {
            decision,
            ...(reason ? { reason } : {}),
            differences: rows
                .slice(start, start + atOnce)
                .map(({ line_id, amount }) => ({ line_id, amount })),
        });
    }
}

// Open ones together, or one that waits for the next bill.
export function waiveForm(
    t: T,
    building: string,
    rows: readonly PriceDifference[],
): RecordCreateDefinition {
    return {
        label: t(rows.length > 1 ? 'difference.waive_all' : 'difference.waive'),
        description: t('difference.waive_hint'),
        fields: [{ name: 'reason', label: t('meters.reason'), long: 500 }],
        save: async ({ reason }) => {
            const [first] = rows;
            await (first.id === null
                ? settle(building, rows, 'waive', reason)
                : writeJson(`${differencesUrl(building)}/${first.id}/status`, {
                      status: 'waived',
                      reason,
                  }));
        },
    };
}
