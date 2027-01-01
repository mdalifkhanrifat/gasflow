<script setup lang="ts">
import { ArrowLeft, Printer } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { useRouter } from 'vue-router';
import { ApiError, readJson, writeJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import AppShell from '@/layouts/AppShell.vue';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';
import { dayIn } from '../../meters/meters';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { usePaymentForm } from '../payments/payments';
import {
    amountUsed,
    dayRange,
    type Invoice,
    type InvoiceLine,
    invoicesUrl,
} from '../billing';
import Corrections from './Corrections.vue';

// One bill with its lines, as it is printed (billing.view). Whoever decides
// (meta.decides) voids it until it is issued; an issued one is corrected
// below the sheet, and its payments are recorded here (meta.records).
const props = defineProps<{ building: string; invoice: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const router = useRouter();
const paymentDialog = useTemplateRef('paymentDialog');
const reasonDialog = useTemplateRef('reasonDialog');
const reasonForm = ref<RecordCreateDefinition>();
const url = `${invoicesUrl(props.building)}/${props.invoice}`;
const bill = ref<Invoice>();
const manages = ref(false);
const records = ref(false);
const decides = ref(false);
const state = ref<'loading' | 'error' | 'missing' | 'ready'>('loading');
const { record, today } = usePricedBuilding(
    props.building,
    () => bill.value?.invoice_no ?? t('invoice.title'),
);

async function read(): Promise<void> {
    const answer = (await readJson(url)) as {
        data: Invoice;
        meta: { manages: boolean; decides: boolean; records: boolean };
    };
    bill.value = answer.data;
    manages.value = answer.meta.manages;
    decides.value = answer.meta.decides;
    records.value = answer.meta.records;
}

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        await read();
        state.value = 'ready';
    } catch (error) {
        state.value =
            error instanceof ApiError && error.status === 404
                ? 'missing'
                : 'error';
    }
}
void load();

// After a correction; the bill stays on the page meanwhile.
async function refresh(): Promise<void> {
    try {
        await read();
    } catch {
        notify(t('module.load_failed'), 'danger');
    }
}

const taken = computed(() =>
    (
        [
            ['invoice.credited', bill.value?.credited],
            ['account.paid', bill.value?.paid],
            ['invoice.written_off', bill.value?.written_off],
        ] as const
    ).filter(([, amount]) => Number(amount ?? 0) > 0),
);
const issued = computed(
    () =>
        bill.value !== undefined &&
        !['draft', 'approved', 'void'].includes(bill.value.status),
);
const payable = computed(
    () => records.value && issued.value && Number(bill.value?.due ?? 0) > 0,
);
const { form: paymentForm, reset } = usePaymentForm({
    building: props.building,
    today,
    bill: () => bill.value,
    received: (payment) =>
        void router.push({
            name: 'building-payment',
            params: { building: props.building, payment: payment.id },
        }),
});
async function startPayment(): Promise<void> {
    reset();
    await paymentDialog.value?.open();
}
const voidable = computed(
    () =>
        decides.value &&
        ['draft', 'approved'].includes(bill.value?.status ?? ''),
);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value, bill.value?.currency);
// A moment as its day at the building.
const day = (moment: string | null): string =>
    moment
        ? formatDate(
              dayIn(record.value?.timezone ?? 'Asia/Dhaka', moment),
              locale.value,
              true,
          )
        : '–';

const dates = computed(() =>
    bill.value
        ? [
              [
                  t('module.period'),
                  dayRange(
                      bill.value.starts_on,
                      bill.value.ends_on,
                      locale.value,
                  ),
              ],
              [t('invoice.issue_date'), day(bill.value.issued_at)],
              [t('dashboard.due'), day(bill.value.due_at)],
          ]
        : [],
);
const reading = computed(() =>
    bill.value
        ? [
              [t('meters.number'), bill.value.meter_number ?? '–'],
              ...(
                  [
                      ['readings.previous', bill.value.previous_reading],
                      ['readings.current', bill.value.current_reading],
                  ] as const
              ).map(([label, value]) => [
                  t(label),
                  value === null
                      ? '–'
                      : formatNumber(Number(value), locale.value),
              ]),
              [
                  t('invoice.used'),
                  amountUsed(
                      bill.value.consumption,
                      bill.value.unit,
                      locale.value,
                  ),
              ],
          ]
        : [],
);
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

const print = (): void => window.print();

async function startEnd(status: 'void' | 'written_off'): Promise<void> {
    reasonForm.value = {
        label: t(status === 'void' ? 'invoice.void' : 'invoice.write_off'),
        description:
            status === 'void'
                ? t('invoice.void_hint')
                : t('invoice.write_off_hint').replace(
                      '{amount}',
                      money(bill.value?.due ?? '0'),
                  ),
        fields: [{ name: 'reason', label: t('meters.reason') }],
        save: async (values) => {
            await writeJson(`${url}/status`, { ...values, status });
            await refresh();
        },
    };
    await nextTick();
    await reasonDialog.value?.open();
}
</script>

<template>
    <ServiceNotice
        v-if="state === 'missing'"
        mode="missing"
        :heading="t('invoice.not_found')"
        :description="t('invoice.not_found_description')"
        :return-to="{ name: 'building-invoices', params: { building } }"
    />
    <AppShell v-else :page-label="t('invoice.title')">
        <StatePanel
            v-if="state === 'loading'"
            state="loading"
            :title="t('module.loading')"
        />
        <StatePanel
            v-else-if="!bill"
            state="error"
            :title="t('module.load_failed')"
        >
            <button type="button" class="ui-button" @click="load">
                {{ t('module.retry') }}
            </button>
        </StatePanel>
        <div v-else class="grid min-w-0 gap-4">
            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <RouterLink
                    :to="{
                        name: 'building-billing-cycle',
                        params: { building, cycle: bill.billing_cycle_id },
                    }"
                    class="ui-button"
                >
                    <ArrowLeft />
                    {{ t('invoice.back') }}
                </RouterLink>
                <div class="ms-auto flex flex-wrap gap-2">
                    <RouterLink
                        v-if="issued"
                        :to="{
                            name: 'building-customer-account',
                            params: { building, customer: bill.customer_id },
                        }"
                        class="ui-button"
                    >
                        {{ t('account.title') }}
                    </RouterLink>
                    <button
                        v-if="payable"
                        type="button"
                        class="ui-button"
                        @click="startPayment"
                    >
                        {{ t('payment.add') }}
                    </button>
                    <button
                        v-if="voidable"
                        type="button"
                        class="ui-button"
                        @click="startEnd('void')"
                    >
                        {{ t('invoice.void') }}
                    </button>
                    <button
                        v-if="decides && issued && Number(bill.due ?? 0) > 0"
                        type="button"
                        class="ui-button"
                        @click="startEnd('written_off')"
                    >
                        {{ t('invoice.write_off') }}
                    </button>
                    <button
                        type="button"
                        class="ui-button ui-button-primary"
                        @click="print"
                    >
                        <Printer />
                        {{ t('invoice.print') }}
                    </button>
                </div>
            </div>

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
                            <StatusBadge
                                entity="invoices"
                                :value="bill.status"
                            />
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
                            <template v-if="record"
                                >{{ record.name }} ·
                            </template>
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
                                        >{{
                                            installmentText(line.installment)
                                        }}</span
                                    >
                                </th>
                                <td
                                    class="text-end whitespace-nowrap tabular-nums"
                                >
                                    {{
                                        amountUsed(
                                            line.quantity,
                                            line.unit === 'm3' ? 'm3' : null,
                                            locale,
                                        )
                                    }}
                                </td>
                                <td
                                    class="text-end whitespace-nowrap tabular-nums"
                                >
                                    {{
                                        formatNumber(
                                            Number(line.rate),
                                            locale,
                                            4,
                                        )
                                    }}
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
            <Corrections
                v-if="issued"
                :building="building"
                :invoice="bill"
                :manages="manages"
                :decides="decides"
                @changed="refresh"
            />
        </div>
        <RecordCreateDialog
            v-if="payable"
            ref="paymentDialog"
            title-id="invoice-payment-title"
            :definition="paymentForm"
            @created="notify(t('module.saved'))"
        />
        <RecordCreateDialog
            v-if="reasonForm"
            ref="reasonDialog"
            title-id="invoice-void-title"
            :definition="reasonForm"
            @created="notify(t('module.saved'))"
        />
    </AppShell>
</template>
