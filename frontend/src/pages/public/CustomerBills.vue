<script setup lang="ts">
import { Printer } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { amountUsed, dayRange, type PrintedInvoice } from '../billing/billing';
import InvoiceSheet from '../billing/invoices/InvoiceSheet.vue';
import { dayIn } from '../meters/meters';

// What one gas supplier billed a customer: what is due, the chosen bill (the
// latest first), every bill and payment, and what the gas cost over time.
export interface BillAccount {
    vendor: string | null;
    timezone: string;
    currency: string;
    billed: string;
    credited: string;
    paid: string;
    balance: string;
    entries: {
        kind:
            | 'invoice'
            | 'credit_note'
            | 'payment'
            | 'refund'
            | 'installment'
            | 'write_off';
        at: string;
        no: string;
        amount: string;
        balance: string;
    }[];
    bills: PrintedInvoice[];
    rates: {
        rate: string;
        unit: string;
        effective_from: string;
        effective_to: string | null;
    }[];
}
const props = defineProps<{ account: BillAccount }>();
const { t, locale } = useLocale();
const chosen = ref(0);
const sheet = useTemplateRef<HTMLElement>('sheet');
const bill = computed(() => props.account.bills[chosen.value]);

const money = (value: string): string =>
    formatMoney(Number(value), locale.value, props.account.currency);
const day = (at: string): string =>
    formatDate(dayIn(props.account.timezone, at), locale.value, true);
const sums = computed(() => [
    [t('account.billed'), money(props.account.billed)],
    ...(Number(props.account.credited) > 0
        ? [[t('invoice.credited'), money(props.account.credited)]]
        : []),
    [t('account.paid'), money(props.account.paid)],
    [
        t(
            Number(props.account.balance) < 0
                ? 'payment.advance'
                : 'invoice.due',
        ),
        money(props.account.balance.replace('-', '')),
    ],
]);
const billColumns = computed(() => [
    { label: t('module.period') },
    { label: t('invoice.used'), align: 'end' as const },
    { label: t('invoice.total'), align: 'end' as const },
    { label: t('invoice.due'), align: 'end' as const },
]);
const entryColumns = computed(() => [
    { label: t('account.day') },
    { label: t('account.entry') },
    { label: t('dashboard.amount'), align: 'end' as const },
    { label: t('account.balance'), align: 'end' as const },
]);
const rateColumns = computed(() => [
    { label: t('my_bills.rate_days') },
    { label: t('invoice.rate'), align: 'end' as const },
]);
// A later version at the same price is no change for the customer.
const changes = computed(
    () =>
        props.account.rates.filter(
            (rate, index, all) =>
                index + 1 < all.length &&
                Number(rate.rate) !== Number(all[index + 1]?.rate),
        ).length,
);
async function choose(row: PrintedInvoice): Promise<void> {
    chosen.value = props.account.bills.indexOf(row);
    await nextTick();
    sheet.value?.scrollIntoView();
}
const print = (): void => window.print();
</script>

<template>
    <section class="grid min-w-0 gap-4">
        <dl
            class="grid grid-cols-2 gap-4 rounded-panel border border-line bg-surface p-4 text-ink shadow-panel sm:grid-cols-4 print:hidden"
        >
            <div v-for="[label, value] in sums" :key="label">
                <dt class="text-xs text-ink-muted">{{ label }}</dt>
                <dd
                    class="mt-1 text-field-output font-semibold wrap-anywhere tabular-nums"
                >
                    {{ value }}
                </dd>
            </div>
        </dl>

        <div v-if="bill" ref="sheet" class="grid min-w-0 scroll-mt-4 gap-4">
            <button
                type="button"
                class="ui-button ui-button-primary justify-self-end print:hidden"
                @click="print"
            >
                <Printer />
                {{ t('invoice.print') }}
            </button>
            <InvoiceSheet :bill="bill" :timezone="account.timezone" />
        </div>

        <div
            class="grid min-w-0 gap-6 max-[30rem]:[--table-padding-inline:0.3125rem] print:hidden"
        >
            <section class="min-w-0">
                <h2 class="mb-2 text-field-output font-semibold text-ink">
                    {{ t('my_bills.all') }}
                </h2>
                <div
                    class="overflow-hidden rounded-panel border border-line bg-surface"
                >
                    <DataTable
                        :label="t('my_bills.all')"
                        :columns="billColumns"
                        :rows="account.bills"
                        :row-key="(row) => row.invoice_no"
                    >
                        <template #default="{ row }">
                            <th scope="row" class="text-start font-medium">
                                <button
                                    type="button"
                                    class="text-start text-primary underline underline-offset-2"
                                    :aria-pressed="row === bill"
                                    @click="choose(row)"
                                >
                                    {{
                                        dayRange(
                                            row.starts_on,
                                            row.ends_on,
                                            locale,
                                        )
                                    }}
                                </button>
                                <StatusBadge
                                    class="mt-1"
                                    entity="invoices"
                                    :value="row.status"
                                    compact
                                />
                            </th>
                            <td class="text-end whitespace-nowrap tabular-nums">
                                {{
                                    amountUsed(
                                        row.consumption,
                                        row.unit,
                                        locale,
                                    )
                                }}
                            </td>
                            <td class="text-end whitespace-nowrap tabular-nums">
                                {{ money(row.total) }}
                            </td>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                            >
                                {{ money(row.due ?? '0') }}
                            </td>
                        </template>
                    </DataTable>
                </div>
            </section>

            <section class="min-w-0">
                <h2 class="mb-2 text-field-output font-semibold text-ink">
                    {{ t('my_bills.account') }}
                </h2>
                <div
                    class="overflow-hidden rounded-panel border border-line bg-surface"
                >
                    <DataTable
                        :label="t('my_bills.account')"
                        :columns="entryColumns"
                        :rows="account.entries"
                        :row-key="(entry) => `${entry.kind} ${entry.no}`"
                    >
                        <template #default="{ row: entry }">
                            <td class="whitespace-nowrap">
                                {{ day(entry.at) }}
                            </td>
                            <th scope="row" class="text-start font-medium">
                                {{ t(`account.kind.${entry.kind}`) }}
                                <span
                                    class="block text-xs font-normal wrap-anywhere text-ink-muted"
                                    >{{ entry.no }}</span
                                >
                            </th>
                            <td class="text-end whitespace-nowrap tabular-nums">
                                {{ money(entry.amount) }}
                            </td>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                            >
                                {{ money(entry.balance) }}
                            </td>
                        </template>
                    </DataTable>
                </div>
            </section>

            <section v-if="account.rates.length" class="min-w-0">
                <h2 class="mb-2 text-field-output font-semibold text-ink">
                    {{ t('my_bills.rates') }}
                </h2>
                <p class="mb-2 text-xs text-ink-muted">
                    {{
                        changes
                            ? t('my_bills.changed').replace(
                                  '{times}',
                                  formatNumber(changes, locale),
                              )
                            : t('my_bills.not_changed')
                    }}
                </p>
                <div
                    class="overflow-hidden rounded-panel border border-line bg-surface"
                >
                    <DataTable
                        :label="t('my_bills.rates')"
                        :columns="rateColumns"
                        :rows="account.rates"
                        :row-key="(rate) => rate.effective_from"
                    >
                        <template #default="{ row: rate }">
                            <th scope="row" class="text-start font-medium">
                                {{
                                    rate.effective_to
                                        ? dayRange(
                                              rate.effective_from,
                                              rate.effective_to,
                                              locale,
                                          )
                                        : t('my_bills.since').replace(
                                              '{day}',
                                              formatDate(
                                                  rate.effective_from,
                                                  locale,
                                                  true,
                                              ),
                                          )
                                }}
                            </th>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                            >
                                {{ money(rate.rate) }}
                            </td>
                        </template>
                    </DataTable>
                </div>
            </section>
        </div>
    </section>
</template>
