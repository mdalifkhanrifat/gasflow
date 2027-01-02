<script setup lang="ts">
import { computed } from 'vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import ReportPage from './ReportPage.vue';
import { type ReportMeta, useReport } from './useReport';

// What each customer owes today, by the days since the due day of the bill
// (billing.view, Phase 11B); the customer's name opens their account.
const ages = [
    'not_due',
    'days_30',
    'days_60',
    'days_90',
    'older',
    'total',
] as const;
type Ages = Record<(typeof ages)[number], string>;
interface Customer {
    id: number;
    name: string;
    flat: string | null;
    building: { id: string; name: string };
    bills: number;
    ages: Ages;
}
interface Arrears {
    data: { customers: Customer[]; totals: Ages };
    meta: ReportMeta;
}

const { t, locale } = useLocale();
const { report, state, load, chosen, choose } = useReport<Arrears>('arrears', [
    'building',
]);
const today = new Date().toLocaleDateString('en-CA', {
    timeZone: 'Asia/Dhaka',
});
const title = computed(() => t('report.arrears'));
const rows = computed<(Customer | 'total')[]>(() => [
    ...(report.value?.data.customers ?? []),
    'total',
]);
const columns = computed(() => [
    { label: t('module.customer') },
    { label: t('ledger.kind.invoice'), align: 'end' as const },
    ...ages.map((age) => ({
        label: t(`report.age.${age}`),
        align: 'end' as const,
    })),
]);
const due = (row: Customer | 'total', age: keyof Ages): string => {
    const amount = Number(
        (row === 'total' ? report.value?.data.totals : row.ages)?.[age] ?? 0,
    );
    return amount === 0 ? '–' : formatMoney(amount, locale.value);
};
function csv(): string[][] {
    const shown = report.value?.data;
    return shown
        ? [
              [
                  t('module.customer'),
                  t('module.flat'),
                  t('buildings.title'),
                  t('ledger.kind.invoice'),
                  ...ages.map((age) => t(`report.age.${age}`)),
              ],
              ...shown.customers.map((customer) => [
                  customer.name,
                  customer.flat ?? '',
                  customer.building.name,
                  String(customer.bills),
                  ...ages.map((age) => customer.ages[age]),
              ]),
              [
                  t('ledger.total'),
                  '',
                  '',
                  '',
                  ...ages.map((age) => shown.totals[age]),
              ],
          ]
        : [];
}
</script>

<template>
    <ReportPage
        :title="title"
        :subtitle="formatDate(today, locale, true)"
        :state="state"
        :meta="report?.meta"
        :building="chosen('building')"
        :filename="`arrears-${today}.csv`"
        :csv="csv"
        @building="choose('building', $event)"
        @retry="load"
    >
        <StatePanel
            v-if="!report?.data.customers.length"
            state="empty"
            :title="t('report.nobody_owes')"
        />
        <DataTable
            v-else
            class="module-listing-table"
            :label="title"
            :columns="columns"
            :rows="rows"
            :row-key="
                (row) =>
                    row === 'total' ? row : `${row.building.id}-${row.id}`
            "
        >
            <template #default="{ row }">
                <th
                    scope="row"
                    data-cell="primary"
                    class="text-start font-medium max-sm:col-span-full max-sm:w-full sm:whitespace-nowrap"
                >
                    <template v-if="row === 'total'">{{
                        t('ledger.total')
                    }}</template>
                    <template v-else>
                        <RouterLink
                            :to="{
                                name: 'building-customer-account',
                                params: {
                                    building: row.building.id,
                                    customer: row.id,
                                },
                            }"
                            class="underline"
                            >{{ row.name }}</RouterLink
                        >
                        <span
                            class="block text-xs font-normal text-ink-muted"
                            >{{
                                [row.flat, row.building.name]
                                    .filter(Boolean)
                                    .join(' · ')
                            }}</span
                        >
                    </template>
                </th>
                <td
                    class="text-end tabular-nums"
                    :class="{ 'max-sm:hidden': row === 'total' }"
                    :data-label="t('ledger.kind.invoice')"
                >
                    {{ row === 'total' ? '' : formatNumber(row.bills, locale) }}
                </td>
                <td
                    v-for="age in ages"
                    :key="age"
                    class="text-end whitespace-nowrap tabular-nums"
                    :class="{
                        'font-semibold': age === 'total' || row === 'total',
                    }"
                    :data-label="t(`report.age.${age}`)"
                >
                    {{ due(row, age) }}
                </td>
            </template>
        </DataTable>
    </ReportPage>
</template>
