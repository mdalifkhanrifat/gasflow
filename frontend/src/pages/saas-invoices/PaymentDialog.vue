<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { textIn } from '../plans/plans';
import {
    invoiceOf,
    invoiceUrl,
    money,
    type PaymentMethod,
    paymentEntity,
    paymentMethods,
    type SaasInvoice,
} from './saasInvoices';

// Records a payment on an open invoice: at most what it still owes (the
// default), succeeded (now, or when it was paid) or pending until the
// provider confirms it. The invoice's new status comes back from the server.
const emit = defineEmits<{ changed: [invoice: SaasInvoice] }>();
const { t, locale } = useLocale();
const { statusLabel } = useStatusCatalogue();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const { busy, write } = useRecordWrite(invoiceOf, (invoice) =>
    emit('changed', invoice),
);
const invoice = ref<SaasInvoice>();
const methods = ref<PaymentMethod[]>([]);
const amount = ref('');
const method = ref('');
const status = ref('succeeded');
const reference = ref('');
const paidAt = ref('');

async function open(row: SaasInvoice): Promise<void> {
    invoice.value = row;
    amount.value = row.due;
    status.value = 'succeeded';
    reference.value = '';
    paidAt.value = '';
    clear();
    dialog.value?.open();
    methods.value = await paymentMethods();
    method.value ||= methods.value[0]?.code ?? '';
}

async function submit(): Promise<void> {
    clear();
    if (!invoice.value) {
        return;
    }
    const saved = await write(
        invoiceUrl(invoice.value, '/payments'),
        {
            amount: amount.value,
            method: method.value,
            status: status.value,
            provider_reference: reference.value.trim() || null,
            paid_at:
                status.value === 'succeeded' && paidAt.value
                    ? new Date(paidAt.value).toISOString()
                    : null,
        },
        t('saas_invoices.payment_recorded'),
        {
            method: 'POST',
            onInvalid: (error) => {
                fromApi(error);
                void focusFirstError(form.value);
            },
        },
    );
    if (saved) {
        dialog.value?.close();
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="saas-payment-title"
        :title="t('saas_invoices.record_payment')"
        :description="invoice?.invoice_no"
    >
        <form
            v-if="invoice"
            ref="form"
            class="grid gap-4"
            novalidate
            @submit.prevent="submit"
        >
            <p class="text-sm text-ink-muted">
                {{
                    t('saas_invoices.still_due').replace(
                        '{amount}',
                        money(invoice.due, invoice, locale),
                    )
                }}
            </p>
            <p v-if="errors.invoice" role="alert" class="text-sm text-danger">
                {{ errors.invoice }}
            </p>
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField
                    v-slot="{ control }"
                    :label="t('saas_invoices.amount')"
                    :error="errors.amount"
                    required
                >
                    <UiInput
                        v-bind="control"
                        v-model="amount"
                        type="number"
                        inputmode="decimal"
                        min="0.01"
                        step="0.01"
                        :max="invoice.due"
                        class="w-full"
                    />
                </FormField>
                <FormField
                    v-slot="{ control }"
                    :label="t('saas_invoices.method')"
                    :error="errors.method"
                    required
                >
                    <NativeSelect
                        v-bind="control"
                        v-model="method"
                        class="w-full"
                    >
                        <option
                            v-for="option in methods"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ textIn(option.name, locale) }}
                        </option>
                    </NativeSelect>
                </FormField>
            </div>
            <FormField
                v-slot="{ control }"
                :label="t('saas_invoices.payment_status')"
                :error="errors.status"
            >
                <NativeSelect v-bind="control" v-model="status" class="w-full">
                    <option value="succeeded">
                        {{ statusLabel(paymentEntity, 'succeeded') }}
                    </option>
                    <option value="pending">
                        {{ statusLabel(paymentEntity, 'pending') }}
                    </option>
                </NativeSelect>
            </FormField>
            <FormField
                v-slot="{ control }"
                :label="t('saas_invoices.reference')"
                :hint="t('saas_invoices.reference_hint')"
                :error="errors.provider_reference"
            >
                <UiInput
                    v-bind="control"
                    v-model="reference"
                    maxlength="180"
                    class="w-full"
                />
            </FormField>
            <FormField
                v-if="status === 'succeeded'"
                v-slot="{ control }"
                :label="t('saas_invoices.paid_at')"
                :hint="t('saas_invoices.paid_at_hint')"
                :error="errors.paid_at"
            >
                <UiInput
                    v-bind="control"
                    v-model="paidAt"
                    type="datetime-local"
                    class="w-full"
                />
            </FormField>
            <div class="flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    class="ui-button"
                    @click="dialog?.close()"
                >
                    {{ t('module.cancel') }}
                </button>
                <button
                    type="submit"
                    class="ui-button ui-button-primary"
                    :disabled="busy || !method"
                >
                    {{ t('saas_invoices.record_payment') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
