<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import type { PrintedInvoice } from '../billing';
import { useInvoiceText } from './invoiceText';

// One bill three times on one A4 page, to cut apart: for the building's
// owner, the customer and who collects the money. Only on paper.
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
const copies = [
    'invoice.copy_owner',
    'invoice.copy_customer',
    'invoice.copy_collector',
] as const;
const facts = computed(() => [
    [
        [t('dashboard.invoice'), props.bill.invoice_no],
        [t('module.customer'), props.bill.customer],
        [
            t('module.flat'),
            [props.building, props.bill.flat].filter(Boolean).join(' · ') ||
                '–',
        ],
        ...dates.value,
    ],
    reading.value,
]);
</script>

<template>
    <div class="invoice-copies hidden text-ink print:block">
        <article
            v-for="copy in copies"
            :key="copy"
            class="invoice-copy break-inside-avoid"
        >
            <header class="flex items-baseline justify-between gap-4">
                <h2 class="font-bold">
                    {{ t('invoice.title')
                    }}<template v-if="bill.vendor"
                        >: {{ bill.vendor }}</template
                    >
                </h2>
                <p class="font-semibold whitespace-nowrap">{{ t(copy) }}</p>
            </header>
            <div class="grid grid-cols-2 gap-x-8">
                <dl v-for="(list, index) in facts" :key="index">
                    <div
                        v-for="[label, value] in list"
                        :key="label"
                        class="flex justify-between gap-3"
                    >
                        <dt class="text-ink-muted">{{ label }}</dt>
                        <dd class="text-end font-medium wrap-anywhere">
                            {{ value }}
                        </dd>
                    </div>
                </dl>
            </div>
            <table class="w-full">
                <thead>
                    <tr>
                        <th class="text-start">{{ t('invoice.charge') }}</th>
                        <th class="text-end">{{ t('invoice.quantity') }}</th>
                        <th class="text-end">{{ t('invoice.rate') }}</th>
                        <th class="text-end">{{ t('dashboard.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(line, index) in bill.lines ?? []" :key="index">
                        <td>
                            {{ line.description }}
                            <span class="text-ink-muted">{{
                                lineNote(line)
                            }}</span>
                        </td>
                        <td class="text-end whitespace-nowrap">
                            {{ quantity(line) }}
                        </td>
                        <td class="text-end whitespace-nowrap">
                            {{ formatNumber(Number(line.rate), locale, 4) }}
                        </td>
                        <td class="text-end whitespace-nowrap">
                            {{ money(line.total) }}
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="flex flex-wrap justify-end gap-x-6 font-semibold">
                <span>{{ t('invoice.total') }}: {{ money(bill.total) }}</span>
                <template v-if="taken.length">
                    <span
                        v-for="[label, amount] in taken"
                        :key="label"
                        class="font-medium"
                        >{{ t(label) }}: −{{ money(amount ?? '0') }}</span
                    >
                    <span
                        >{{ t('invoice.due') }}:
                        {{ money(bill.due ?? '0') }}</span
                    >
                </template>
            </p>
        </article>
    </div>
</template>

<style scoped>
@page invoice-copies {
    size: A4 portrait;
    margin: 8mm;
}

.invoice-copies + .invoice-copies {
    break-before: page;
}

.invoice-copies {
    page: invoice-copies;
    font-size: 8pt;
    line-height: 1.35;
}

/* A third of the page each; a bill with many lines may take more. */
.invoice-copy {
    display: grid;
    align-content: start;
    gap: 2mm;
    min-height: 92mm;
    padding-block: 3mm;
}

.invoice-copy + .invoice-copy {
    border-top: 1px dashed var(--ink-muted);
}

.invoice-copy header {
    font-size: 10pt;
}

.invoice-copy :is(th, td) {
    border-bottom: 1px solid var(--line);
    padding: 0.5mm 1mm;
}
</style>
