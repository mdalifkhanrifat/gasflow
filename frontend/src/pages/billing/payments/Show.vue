<script setup lang="ts">
import { ArrowLeft, Printer } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { ApiError, readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import AppShell from '@/layouts/AppShell.vue';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';
import { dayIn } from '../../meters/meters';
import { usePricedBuilding } from '../../tariffs/tariffs';
import {
    type Payment,
    paymentsUrl,
    reverseForm,
    usePaymentMethods,
} from './payments';
import Refunds from './Refunds.vue';

// The receipt of one payment, as it is printed (billing.view), with the bills
// or installments it settled. Whoever decides (meta.decides) takes it back.
const props = defineProps<{ building: string; payment: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const { methodName } = usePaymentMethods();
const dialog = useTemplateRef('dialog');
const form = ref<RecordCreateDefinition>();
const receipt = ref<Payment>();
const manages = ref(false);
const decides = ref(false);
const state = ref<'loading' | 'error' | 'missing' | 'ready'>('loading');
const { record } = usePricedBuilding(
    props.building,
    () => receipt.value?.payment_no ?? t('payment.receipt'),
);

async function read(): Promise<void> {
    const answer = (await readJson(
        `${paymentsUrl(props.building)}/${props.payment}`,
    )) as { data: Payment; meta: { manages: boolean; decides: boolean } };
    receipt.value = answer.data;
    manages.value = answer.meta.manages;
    decides.value = answer.meta.decides;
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

// After its advance moved; the receipt stays on the page meanwhile.
async function refresh(): Promise<void> {
    try {
        await read();
    } catch {
        notify(t('module.load_failed'), 'danger');
    }
}

// Money asked back is no advance any more, unless it was refused.
const refunded = computed(() =>
    (receipt.value?.refunds ?? []).filter(
        ({ status }) => status !== 'rejected',
    ),
);

const money = (value: string): string =>
    formatMoney(Number(value), locale.value, receipt.value?.currency);
const settled = computed(() =>
    (receipt.value?.allocations ?? []).filter(
        ({ status }) => status === 'active',
    ),
);
const facts = computed(() =>
    receipt.value
        ? [
              [
                  t('payment.day'),
                  receipt.value.received_at
                      ? formatDate(
                            dayIn(
                                record.value?.timezone ?? 'Asia/Dhaka',
                                receipt.value.received_at,
                            ),
                            locale.value,
                            true,
                        )
                      : '–',
              ],
              [t('payment.method'), methodName(receipt.value.method)],
              ...(receipt.value.reference
                  ? [[t('payment.reference'), receipt.value.reference]]
                  : []),
              ...(receipt.value.received_by
                  ? [[t('payment.received_by'), receipt.value.received_by.name]]
                  : []),
          ]
        : [],
);

const print = (): void => window.print();

async function startReverse(): Promise<void> {
    if (!receipt.value) {
        return;
    }
    form.value = reverseForm(
        t,
        props.building,
        receipt.value,
        () => void refresh(),
    );
    await nextTick();
    await dialog.value?.open();
}
</script>

<template>
    <ServiceNotice
        v-if="state === 'missing'"
        mode="missing"
        :heading="t('payment.not_found')"
        :description="t('payment.not_found_description')"
        :return-to="{ name: 'building-payments', params: { building } }"
    />
    <AppShell v-else :page-label="t('payment.receipt')">
        <StatePanel
            v-if="state === 'loading'"
            state="loading"
            :title="t('module.loading')"
        />
        <StatePanel
            v-else-if="!receipt"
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
                    :to="{ name: 'building-payments', params: { building } }"
                    class="ui-button"
                >
                    <ArrowLeft />
                    {{ t('navigation.payments') }}
                </RouterLink>
                <div class="ms-auto flex flex-wrap gap-2">
                    <RouterLink
                        :to="{
                            name: 'building-customer-account',
                            params: { building, customer: receipt.customer.id },
                        }"
                        class="ui-button"
                    >
                        {{ t('account.title') }}
                    </RouterLink>
                    <button
                        v-if="
                            decides &&
                            receipt.status === 'succeeded' &&
                            !refunded.length
                        "
                        type="button"
                        class="ui-button"
                        @click="startReverse"
                    >
                        {{ t('payment.reverse') }}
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
                            {{ t('payment.receipt') }}
                        </h1>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <p
                                class="text-field-output font-semibold wrap-anywhere text-ink"
                            >
                                {{ receipt.payment_no }}
                            </p>
                            <StatusBadge
                                entity="payments"
                                :value="receipt.status"
                            />
                        </div>
                    </div>
                    <div v-if="receipt.vendor" class="min-w-0 text-xs">
                        <p class="text-ink-muted">{{ t('payment.to') }}</p>
                        <p
                            class="mt-1 text-field-output font-semibold wrap-anywhere text-ink"
                        >
                            {{ receipt.vendor }}
                        </p>
                    </div>
                </header>

                <div
                    class="grid gap-4 p-4 text-xs sm:grid-cols-2 sm:p-6 print:grid-cols-2 print:p-4"
                >
                    <div class="text-ink-muted">
                        <h2 class="text-field-label font-medium">
                            {{ t('payment.from') }}
                        </h2>
                        <p
                            class="mt-1 text-field-output font-semibold wrap-anywhere text-ink"
                        >
                            {{ receipt.customer.name }}
                        </p>
                        <p v-if="record" class="mt-1">{{ record.name }}</p>
                    </div>
                    <dl class="grid content-start gap-2">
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

                <dl
                    class="grid gap-2 border-t border-line p-4 text-field-output sm:p-6 print:p-4"
                >
                    <div
                        v-for="share in settled"
                        :key="share.invoice?.id ?? share.installment?.id"
                        class="flex justify-between gap-3"
                    >
                        <dt
                            v-if="share.installment"
                            class="min-w-0 wrap-anywhere"
                        >
                            {{
                                t('payment.installment')
                                    .replace(
                                        '{no}',
                                        formatNumber(
                                            share.installment.no,
                                            locale,
                                        ),
                                    )
                                    .replace(
                                        '{agreement}',
                                        share.installment.agreement_no,
                                    )
                            }}
                        </dt>
                        <dt
                            v-else-if="share.invoice"
                            class="min-w-0 wrap-anywhere"
                        >
                            {{ t('invoice.title') }}
                            <RouterLink
                                :to="{
                                    name: 'building-invoice',
                                    params: {
                                        building,
                                        invoice: share.invoice.id,
                                    },
                                }"
                                class="underline"
                                >{{ share.invoice.invoice_no }}</RouterLink
                            >
                        </dt>
                        <dd class="tabular-nums">{{ money(share.amount) }}</dd>
                    </div>
                    <div
                        v-for="refund in refunded"
                        :key="refund.id"
                        class="flex justify-between gap-3"
                    >
                        <dt class="flex min-w-0 flex-wrap items-center gap-2">
                            {{ t('refund.line') }}
                            <StatusBadge
                                entity="refunds"
                                :value="refund.status"
                                compact
                            />
                        </dt>
                        <dd class="tabular-nums">
                            {{ money(refund.amount) }}
                        </dd>
                    </div>
                    <div
                        v-if="Number(receipt.unallocated) > 0"
                        class="flex justify-between gap-3"
                    >
                        <dt>{{ t('payment.advance_kept') }}</dt>
                        <dd class="tabular-nums">
                            {{ money(receipt.unallocated) }}
                        </dd>
                    </div>
                    <div
                        class="flex justify-between gap-3 border-t border-line pt-2.5 font-semibold"
                    >
                        <dt>{{ t('payment.total') }}</dt>
                        <dd class="tabular-nums">
                            {{ money(receipt.amount) }}
                        </dd>
                    </div>
                </dl>
                <p
                    v-if="receipt.notes"
                    class="px-4 pb-4 text-xs whitespace-pre-line text-ink-muted sm:px-6 sm:pb-6 print:px-4"
                >
                    {{ receipt.notes }}
                </p>
            </article>
            <Refunds
                :building="building"
                :payment="receipt"
                :manages="manages"
                :decides="decides"
                :timezone="record?.timezone ?? 'Asia/Dhaka'"
                @changed="refresh"
            />
        </div>
        <RecordCreateDialog
            v-if="form"
            ref="dialog"
            title-id="payment-reverse-title"
            :definition="form"
            @created="notify(t('module.saved'))"
        />
    </AppShell>
</template>
