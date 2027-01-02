<script setup lang="ts">
import { computed } from 'vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { dayIn } from '../../meters/meters';
import {
    amountUsed,
    dayRange,
    type InvoiceLine,
    type PrintedInvoice,
} from '../billing';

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

const taken = computed(() =>
    (
        [
            ['invoice.credited', props.bill.credited],
            ['account.paid', props.bill.paid],
            ['invoice.written_off', props.bill.written_off],
        ] as const
    ).filter(([, amount]) => Number(amount ?? 0) > 0),
);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value, props.bill.currency);
// A moment as its day at the building.
const day = (moment: string | null): string =>
    moment
        ? formatDate(dayIn(props.timezone, moment), locale.value, true)
        : '–';

const dates = computed(() => [
    [
        t('module.period'),
        dayRange(props.bill.starts_on, props.bill.ends_on, locale.value),
    ],
    [t('invoice.issue_date'), day(props.bill.issued_at)],
    [t('dashboard.due'), day(props.bill.due_at)],
]);
const reading = computed(() => [
    [t('meters.number'), props.bill.meter_number ?? '–'],
    ...(
        [
            ['readings.previous', props.bill.previous_reading],
            ['readings.current', props.bill.current_reading],
        ] as const
    ).map(([label, value]) => [
        t(label),
        value === null ? '–' : formatNumber(Number(value), locale.value),
    ]),
    [
        t('invoice.used'),
        amountUsed(props.bill.consumption, props.bill.unit, locale.value),
    ],
]);
const installmentText = (
    part: NonNullable<InvoiceLine['installment']>,
): string =>
    t('installation.line')
        .replace('{no}', formatNumber(part.no, locale.value))
        .replace('{of}', formatNumber(part.of, locale.value))
        .replace('{day}', formatDate(part.due_on, locale.value, true))
        .replace('{agreement}', part.agreement_no);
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
                                v-if="line.from && line.to"
                                class="block text-xs font-normal text-ink-muted"
                                >{{
                                    dayRange(line.from, line.to, locale)
                                }}</span
                            >
                            <span
                                v-else-if="line.corrects"
                                class="block text-xs font-normal wrap-anywhere text-ink-muted"
                                >{{
                                    t('difference.corrects')
                                        .replace(
                                            '{invoice}',
                                            line.corrects.invoice_no,
                                        )
                                        .replace(
                                            '{days}',
                                            dayRange(
                                                line.corrects.starts_on,
                                                line.corrects.ends_on,
                                                locale,
                                            ),
                                        )
                                }}</span
                            >
                            <span
                                v-else-if="line.installment"
                                class="block text-xs font-normal wrap-anywhere text-ink-muted"
                                >{{ installmentText(line.installment) }}</span
                            >
                        </th>
                        <td class="text-end whitespace-nowrap tabular-nums">
                            {{
                                amountUsed(
                                    line.quantity,
                                    line.unit === 'm3' ? 'm3' : null,
                                    locale,
                                )
                            }}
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
