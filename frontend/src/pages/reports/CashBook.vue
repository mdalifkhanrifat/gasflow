<script setup lang="ts">
import { computed } from 'vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatMonth } from '@/lib/format';
import type { LedgerKind } from '../ledger/ledger';
import ReportPage from './ReportPage.vue';
import { type ReportMeta, useReport } from './useReport';

// What came in and went out in a month, and what was left after each, of
// cash or of another account that holds money (billing.view, Phase 11B).
const accounts = ['cash', 'bank', 'wallet', 'other_money'] as const;
interface Entry {
    id: number;
    day: string;
    kind: LedgerKind;
    reversed: boolean;
    number: string | null;
    customer: string | null;
    building: { id: string; name: string } | null;
    payment_id: string | null;
    debit: string;
    credit: string;
    balance: string;
}
interface CashBook {
    data: {
        month: string;
        account: (typeof accounts)[number];
        opening: string;
        in: string;
        out: string;
        closing: string;
        entries: Entry[];
    };
    meta: ReportMeta & { months: string[] };
}

const { t, locale } = useLocale();
const { report, state, load, chosen, choose } = useReport<CashBook>(
    'cash-book',
    ['month', 'account', 'building'],
);
const book = computed(() => report.value?.data);
const title = computed(() =>
    book.value && book.value.account !== 'cash'
        ? t('report.book_of').replace(
              '{account}',
              t(`ledger.accounts.${book.value.account}`),
          )
        : t('report.cash_book'),
);
const month = computed(() =>
    book.value ? formatMonth(book.value.month, locale.value) : '',
);
type Row = Entry | 'opening' | 'closing';
const rows = computed<Row[]>(() => [
    'opening',
    ...(book.value?.entries ?? []),
    'closing',
]);
const columns = computed(() => [
    { label: t('account.day') },
    { label: t('report.entry') },
    { label: t('module.customer') },
    { label: t('report.in'), align: 'end' as const },
    { label: t('report.out'), align: 'end' as const },
    { label: t('report.left'), align: 'end' as const },
]);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value);
const moved = (value: string): string =>
    Number(value) === 0 ? '–' : money(value);
function what(entry: Entry): string {
    const kind = t(`ledger.kind.${entry.kind}`);
    return entry.reversed ? t('ledger.reversed').replace('{kind}', kind) : kind;
}
function csv(): string[][] {
    const shown = book.value;
    return shown
        ? [
              [
                  t('account.day'),
                  t('report.entry'),
                  t('ledger.entry_number'),
                  t('module.customer'),
                  t('buildings.title'),
                  t('report.in'),
                  t('report.out'),
                  t('report.left'),
              ],
              ['', t('ledger.opening'), '', '', '', '', '', shown.opening],
              ...shown.entries.map((entry) => [
                  entry.day,
                  what(entry),
                  entry.number ?? '',
                  entry.customer ?? '',
                  entry.building?.name ?? '',
                  entry.debit,
                  entry.credit,
                  entry.balance,
              ]),
              [
                  '',
                  t('ledger.closing'),
                  '',
                  '',
                  '',
                  shown.in,
                  shown.out,
                  shown.closing,
              ],
          ]
        : [];
}
</script>

<template>
    <ReportPage
        :title="title"
        :subtitle="month"
        :state="state"
        :meta="report?.meta"
        :building="chosen('building')"
        :filename="`${book?.account}-${book?.month}.csv`"
        :csv="csv"
        @building="choose('building', $event)"
        @retry="load"
    >
        <template #choices>
            <NativeSelect
                :model-value="book?.month ?? ''"
                :aria-label="t('ledger.month')"
                @update:model-value="choose('month', $event)"
            >
                <option
                    v-for="value in report?.meta.months.length
                        ? report.meta.months
                        : [book?.month ?? '']"
                    :key="value"
                    :value="value"
                >
                    {{ formatMonth(value, locale) }}
                </option>
            </NativeSelect>
            <NativeSelect
                :model-value="book?.account ?? 'cash'"
                :aria-label="t('ledger.account')"
                @update:model-value="choose('account', $event)"
            >
                <option v-for="name in accounts" :key="name" :value="name">
                    {{ t(`ledger.accounts.${name}`) }}
                </option>
            </NativeSelect>
        </template>
        <DataTable
            v-if="book"
            class="module-listing-table"
            :label="title"
            :columns="columns"
            :rows="rows"
            :row-key="(row) => (typeof row === 'string' ? row : String(row.id))"
        >
            <template #default="{ row }">
                <template v-if="typeof row === 'string'">
                    <th
                        scope="row"
                        data-cell="primary"
                        class="text-start font-semibold max-sm:col-span-full max-sm:w-full"
                    >
                        {{ t(`ledger.${row}`) }}
                    </th>
                    <td class="max-sm:hidden"></td>
                    <td class="max-sm:hidden"></td>
                    <td
                        class="text-end font-semibold whitespace-nowrap tabular-nums"
                        :class="{ 'max-sm:hidden': row === 'opening' }"
                        :data-label="t('report.in')"
                    >
                        {{ row === 'closing' ? money(book.in) : '' }}
                    </td>
                    <td
                        class="text-end font-semibold whitespace-nowrap tabular-nums"
                        :class="{ 'max-sm:hidden': row === 'opening' }"
                        :data-label="t('report.out')"
                    >
                        {{ row === 'closing' ? money(book.out) : '' }}
                    </td>
                    <td
                        class="text-end font-semibold whitespace-nowrap tabular-nums"
                        :data-label="t('report.left')"
                    >
                        {{ money(book[row]) }}
                    </td>
                </template>
                <template v-else>
                    <th
                        scope="row"
                        data-cell="primary"
                        class="text-start font-medium max-sm:col-span-full max-sm:w-full sm:whitespace-nowrap"
                    >
                        {{ formatDate(row.day, locale) }}
                    </th>
                    <td :data-label="t('report.entry')">
                        {{ what(row) }}
                        <RouterLink
                            v-if="row.building && row.payment_id"
                            :to="{
                                name: 'building-payment',
                                params: {
                                    building: row.building.id,
                                    payment: row.payment_id,
                                },
                            }"
                            class="block text-xs underline"
                            >{{ row.number }}</RouterLink
                        >
                        <span v-else class="block text-xs text-ink-muted">{{
                            row.number
                        }}</span>
                    </td>
                    <td :data-label="t('module.customer')">
                        {{ row.customer }}
                        <span class="block text-xs text-ink-muted">{{
                            row.building?.name
                        }}</span>
                    </td>
                    <td
                        class="text-end whitespace-nowrap tabular-nums"
                        :data-label="t('report.in')"
                    >
                        {{ moved(row.debit) }}
                    </td>
                    <td
                        class="text-end whitespace-nowrap tabular-nums"
                        :data-label="t('report.out')"
                    >
                        {{ moved(row.credit) }}
                    </td>
                    <td
                        class="text-end whitespace-nowrap tabular-nums"
                        :data-label="t('report.left')"
                    >
                        {{ money(row.balance) }}
                    </td>
                </template>
            </template>
        </DataTable>
    </ReportPage>
</template>
