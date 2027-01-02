<script setup lang="ts">
import { computed } from 'vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import type { PrintedInvoice } from '../billing';
import { useInvoiceText } from './invoiceText';

// One bill as it is printed: for who reads the building's bills, and for
// the customer who opens it with a link (without the building's name).
const props = withDefaults(
    defineProps<{
        bill: PrintedInvoice;
        building?: string;
        timezone?: string;
    }>(),
    { building: undefined, timezone: 'Asia/Dhaka' },
);
const { t, locale } = useLocale();
const { money, taken, dates, reading, quantity, lineNote } =
    useInvoiceText(props);
const columns = computed(() => [
    { label: t('invoice.charge') },
    { label: t('invoice.quantity'), align: 'end' as const },
    { label: t('invoice.rate'), align: 'end' as const },
    { label: t('dashboard.amount'), align: 'end' as const },
]);
</script>

<template>
    <article
        class="invoice-sheet min-w-0 rounded-panel border border-line bg-surface text-ink shadow-panel print:rounded-none print:border-0 print:shadow-none"
    >
        <header
            class="flex flex-wrap items-start justify-between gap-5 border-b border-line p-4 sm:p-6 print:p-4"
        >
            <div class="min-w-0">
                <h1 class="text-page-title font-bold text-ink">
                    {{ t('invoice.title') }}
                </h1>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <p
                        class="text-field-output font-semibold wrap-anywhere text-ink"
                    >
                        {{ bill.invoice_no }}
                    </p>
                    <StatusBadge entity="invoices" :value="bill.status" />
                </div>
            </div>
            <div v-if="bill.vendor" class="min-w-0 text-xs">
                <p class="text-ink-muted">{{ t('invoice.from') }}</p>
                <p
                    class="mt-1 text-field-output font-semibold wrap-anywhere text-ink"
                >
                    {{ bill.vendor }}
                </p>
            </div>
        </header>

        <div
            class="grid gap-4 p-4 text-xs sm:grid-cols-2 sm:p-6 lg:grid-cols-3 print:grid-cols-3 print:p-4"
        >
            <div class="text-ink-muted">
                <h2 class="text-field-label font-medium">
                    {{ t('invoice.bill_to') }}
                </h2>
                <p
                    class="mt-1 text-field-output font-semibold wrap-anywhere text-ink"
                >
                    {{ bill.customer }}
                </p>
                <p class="mt-1">
                    <template v-if="building">{{ building }} · </template>
                    {{ t('module.flat') }} {{ bill.flat ?? '–' }}
                </p>
            </div>
            <dl
                v-for="(facts, index) in [dates, reading]"
                :key="index"
                class="grid content-start gap-2"
            >
                <div
                    v-for="[label, value] in facts"
                    :key="label"
                    class="flex justify-between gap-3"
                >
                    <dt class="text-ink-muted">{{ label }}</dt>
                    <dd
                        class="text-end font-medium wrap-anywhere text-ink tabular-nums"
                    >
                        {{ value }}
                    </dd>
                </div>
            </dl>
        </div>

        <section class="min-w-0 px-4 sm:px-6 print:px-4">
            <h2 class="mb-2 text-field-output font-semibold text-ink">
                {{ t('invoice.charges') }}
            </h2>
            <div
                class="overflow-hidden rounded-panel border border-line max-[30rem]:[--table-padding-inline:0.3125rem]"
            >
                <DataTable
                    :label="t('invoice.charges')"
                    :columns="columns"
                    :rows="bill.lines ?? []"
                    :row-key="
                        (line) =>
                            `${line.description} ${line.from} ${line.corrects?.invoice_no} ${line.installment?.agreement_no} ${line.installment?.no}`
                    "
                >
                    <template #default="{ row: line }">
                        <th scope="row" class="text-start font-medium">
                            {{ line.description }}
                            <span
                                v-if="lineNote(line)"
                                class="block text-xs font-normal wrap-anywhere text-ink-muted"
                                >{{ lineNote(line) }}</span
                            >
                        </th>
                        <td class="text-end whitespace-nowrap tabular-nums">
                            {{ quantity(line) }}
                        </td>
                        <td class="text-end whitespace-nowrap tabular-nums">
                            {{ formatNumber(Number(line.rate), locale, 4) }}
                        </td>
                        <td
                            class="text-end font-semibold whitespace-nowrap tabular-nums"
                        >
                            {{ money(line.total) }}
                        </td>
                    </template>
                </DataTable>
            </div>
        </section>

        <footer
            class="flex justify-end p-4 sm:p-6 print:break-inside-avoid print:p-4"
        >
            <dl
                class="grid w-full max-w-xs gap-2 border-t border-line pt-2.5 text-field-output font-semibold"
            >
                <div class="flex justify-between gap-2">
                    <dt>{{ t('invoice.total') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(bill.total) }}
                    </dd>
                </div>
                <template v-if="taken.length">
                    <div
                        v-for="[label, amount] in taken"
                        :key="label"
                        class="flex justify-between gap-2 font-medium text-ink-muted"
                    >
                        <dt>{{ t(label) }}</dt>
                        <dd class="tabular-nums">
                            −{{ money(amount ?? '0') }}
                        </dd>
                    </div>
                    <div
                        class="flex justify-between gap-2 border-t border-line pt-2"
                    >
                        <dt>{{ t('invoice.due') }}</dt>
                        <dd class="tabular-nums">
                            {{ money(bill.due ?? '0') }}
                        </dd>
                    </div>
                </template>
            </dl>
        </footer>
    </article>
</template>
