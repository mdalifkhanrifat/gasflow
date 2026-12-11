<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { readJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import { formatMoney } from '@/lib/format';
import { readTablePage } from '@/lib/tableQuery';
import { today } from '../plans/plans';
import {
    platformSubscriptionsUrl,
    type Subscription,
    subscriptionTerms,
} from '../subscriptions/subscriptions';
import {
    invoiceOf,
    platformInvoicesUrl,
    type SaasInvoice,
} from './saasInvoices';

// Issues a SaaS invoice to a running subscription: the amount starts at its
// version's price, the due day a week from today; the number, currency and
// issue time come from the server.
const emit = defineEmits<{ changed: [invoice: SaasInvoice] }>();
const { t, locale } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const { busy, write } = useRecordWrite(invoiceOf, (invoice) =>
    emit('changed', invoice),
);
const subscriptions = ref<Subscription[]>([]);
const loading = ref(false);
const subscriptionId = ref('');
const subtotal = ref('');
const taxTotal = ref('0');
const dueOn = ref('');

const chosen = computed(() =>
    subscriptions.value.find((row) => String(row.id) === subscriptionId.value),
);
const total = computed(() => {
    const sum = Number(subtotal.value || 0) + Number(taxTotal.value || 0);
    return Number.isFinite(sum)
        ? formatMoney(sum, locale.value, chosen.value?.version.currency)
        : '';
});

function weekFromToday(): string {
    const day = new Date();
    day.setDate(day.getDate() + 7);
    return day.toLocaleDateString('en-CA');
}

function choose(id: string): void {
    subscriptionId.value = id;
    subtotal.value = chosen.value?.version.price ?? '';
}

function label(row: Subscription): string {
    return `${row.organization?.name ?? ''} · ${row.building.name} — ${subscriptionTerms(row, locale.value, t)}`;
}

async function open(): Promise<void> {
    clear();
    taxTotal.value = '0';
    dueOn.value = weekFromToday();
    dialog.value?.open();
    loading.value = true;
    try {
        const params = new URLSearchParams({
            'filter[status]': 'trial,active,past_due,grace',
            sort: 'building',
            per_page: '100',
        });
        subscriptions.value = readTablePage(
            await readJson(`${platformSubscriptionsUrl}?${params.toString()}`),
            (item) => item as Subscription,
        ).rows;
    } finally {
        loading.value = false;
    }
    choose(String(subscriptions.value[0]?.id ?? ''));
}

async function submit(): Promise<void> {
    clear();
    const saved = await write(
        platformInvoicesUrl,
        {
            subscription_id: Number(subscriptionId.value),
            subtotal: subtotal.value,
            tax_total: taxTotal.value || '0',
            due_on: dueOn.value || null,
        },
        t('saas_invoices.issued'),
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
        title-id="issue-invoice-title"
        :title="t('saas_invoices.issue')"
        :description="t('saas_invoices.issue_description')"
    >
        <form ref="form" class="grid gap-4" novalidate @submit.prevent="submit">
            <p v-if="loading" class="text-sm text-ink-muted">
                {{ t('module.loading') }}
            </p>
            <p v-else-if="!subscriptions.length" class="text-sm text-ink-muted">
                {{ t('saas_invoices.no_running') }}
            </p>
            <template v-else>
                <FormField
                    v-slot="{ control }"
                    :label="t('saas_invoices.subscription')"
                    :error="errors.subscription_id"
                    required
                >
                    <NativeSelect
                        v-bind="control"
                        :model-value="subscriptionId"
                        class="w-full"
                        @update:model-value="choose(String($event))"
                    >
                        <option
                            v-for="row in subscriptions"
                            :key="row.id"
                            :value="String(row.id)"
                        >
                            {{ label(row) }}
                        </option>
                    </NativeSelect>
                </FormField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        v-slot="{ control }"
                        :label="t('saas_invoices.subtotal')"
                        :error="errors.subtotal"
                        required
                    >
                        <UiInput
                            v-bind="control"
                            v-model="subtotal"
                            type="number"
                            inputmode="decimal"
                            min="0"
                            step="0.01"
                            class="w-full"
                        />
                    </FormField>
                    <FormField
                        v-slot="{ control }"
                        :label="t('saas_invoices.tax')"
                        :error="errors.tax_total"
                    >
                        <UiInput
                            v-bind="control"
                            v-model="taxTotal"
                            type="number"
                            inputmode="decimal"
                            min="0"
                            step="0.01"
                            class="w-full"
                        />
                    </FormField>
                </div>
                <FormField
                    v-slot="{ control }"
                    :label="t('saas_invoices.due_on')"
                    :hint="t('saas_invoices.due_on_hint')"
                    :error="errors.due_on"
                >
                    <UiInput
                        v-bind="control"
                        v-model="dueOn"
                        type="date"
                        :min="today()"
                        class="w-full"
                    />
                </FormField>
                <p class="text-sm">
                    {{ t('saas_invoices.total') }}:
                    <strong class="tabular-nums">{{ total }}</strong>
                </p>
            </template>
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
                    :disabled="busy || !subscriptionId"
                >
                    {{ t('saas_invoices.issue') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
