<script setup lang="ts">
import { Ban, CreditCard } from '@lucide/vue';
import { computed, ref, useTemplateRef, watch } from 'vue';
import RecordHistory from '@/components/app/detail/RecordHistory.vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/format';
import { textIn } from '../plans/plans';
import {
    billedTo,
    invoiceEntity,
    invoiceMoves,
    isOpen,
    money,
    type PaymentMethod,
    paymentEntity,
    paymentMethods,
    planName,
    type SaasInvoice,
    type SaasPayment,
} from './saasInvoices';

// One SaaS invoice: its amounts, what is paid and due, its dates, and its
// payments (oldest first) with their status. The platform's manager records
// a payment, decides or refunds one, and voids or marks the invoice overdue.
const props = defineProps<{
    invoice: SaasInvoice | undefined;
    canManage: boolean;
}>();
const emit = defineEmits<{
    pay: [invoice: SaasInvoice];
    moveInvoice: [invoice: SaasInvoice];
    movePayment: [invoice: SaasInvoice, payment: SaasPayment];
}>();
const { t, locale } = useLocale();
const dialog = useTemplateRef('dialog');
const methods = ref<PaymentMethod[]>([]);

watch(
    () => props.invoice?.payments?.length,
    async (count) => {
        if (count && !methods.value.length) {
            methods.value = await paymentMethods().catch(() => []);
        }
    },
);

const amounts = computed(() => {
    const invoice = props.invoice;
    if (!invoice) {
        return [];
    }
    return [
        { label: t('saas_invoices.subtotal'), value: invoice.subtotal },
        { label: t('saas_invoices.tax'), value: invoice.tax_total },
        { label: t('saas_invoices.total'), value: invoice.total },
        { label: t('saas_invoices.paid'), value: invoice.paid },
        { label: t('saas_invoices.due'), value: invoice.due, strong: true },
    ];
});

// Whether a payment can still move (pending → decided, succeeded → refunded).
function movable(payment: SaasPayment): boolean {
    return ['pending', 'succeeded'].includes(payment.status);
}

function methodName(code: string): string {
    const method = methods.value.find((row) => row.code === code);
    return method ? textIn(method.name, locale.value) : code;
}

function date(value: string | null): string {
    return value ? formatDate(value, locale.value, true) : '—';
}

defineExpose({
    open: () => dialog.value?.open(),
    close: () => dialog.value?.close(),
});
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="saas-invoice-sheet-title"
        layout="sheet"
        :title="invoice?.invoice_no ?? t('saas_invoices.title')"
        :description="invoice ? billedTo(invoice) : undefined"
    >
        <template v-if="invoice">
            <div class="mb-5 flex flex-wrap items-center gap-x-3 gap-y-1">
                <StatusBadge :entity="invoiceEntity" :value="invoice.status" />
                <span class="text-sm text-ink-muted">{{
                    planName(invoice, locale)
                }}</span>
            </div>

            <div v-if="canManage" class="mb-5 flex flex-wrap gap-2">
                <button
                    v-if="isOpen(invoice)"
                    type="button"
                    class="ui-button ui-button-primary"
                    @click="emit('pay', invoice)"
                >
                    <CreditCard />
                    {{ t('saas_invoices.record_payment') }}
                </button>
                <button
                    v-if="invoiceMoves(invoice).length"
                    type="button"
                    class="ui-button"
                    @click="emit('moveInvoice', invoice)"
                >
                    <Ban />
                    {{ t('saas_invoices.change_status') }}
                </button>
            </div>

            <dl class="mb-5 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                <template v-for="row in amounts" :key="row.label">
                    <dt class="text-ink-muted">{{ row.label }}</dt>
                    <dd
                        class="text-end tabular-nums"
                        :class="{ 'font-semibold': row.strong }"
                    >
                        {{ money(row.value, invoice, locale) }}
                    </dd>
                </template>
                <dt class="text-ink-muted">
                    {{ t('saas_invoices.issued_at') }}
                </dt>
                <dd class="text-end">{{ date(invoice.issued_at) }}</dd>
                <dt class="text-ink-muted">{{ t('saas_invoices.due_at') }}</dt>
                <dd class="text-end">{{ date(invoice.due_at) }}</dd>
            </dl>

            <h3 class="mb-2 text-sm font-semibold">
                {{ t('saas_invoices.payments') }}
            </h3>
            <p v-if="!invoice.payments?.length" class="text-sm text-ink-muted">
                {{ t('saas_invoices.no_payments') }}
            </p>
            <ul v-else class="grid gap-2">
                <li
                    v-for="payment in invoice.payments"
                    :key="payment.id"
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-panel border border-line px-4 py-3 text-sm"
                >
                    <span class="font-semibold tabular-nums">{{
                        money(payment.amount, invoice, locale)
                    }}</span>
                    <span>{{ methodName(payment.method) }}</span>
                    <StatusBadge
                        :entity="paymentEntity"
                        :value="payment.status"
                        compact
                    />
                    <span class="text-ink-muted">{{
                        date(payment.paid_at ?? payment.created_at)
                    }}</span>
                    <span
                        v-if="payment.provider_reference"
                        class="text-ink-muted"
                        >{{ payment.provider_reference }}</span
                    >
                    <button
                        v-if="canManage && movable(payment)"
                        type="button"
                        class="ui-button ms-auto"
                        @click="emit('movePayment', invoice, payment)"
                    >
                        {{ t('saas_invoices.change_status') }}
                    </button>
                </li>
            </ul>

            <RecordHistory
                :key="invoice.id"
                class="mt-5"
                type="saas-invoice"
                :record="invoice"
            />
        </template>
    </FormDialog>
</template>
