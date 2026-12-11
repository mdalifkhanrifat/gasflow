<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiTextarea from '@/components/ui/UiTextarea.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { invoiceOf, type SaasInvoice } from './saasInvoices';

// Moves an invoice or one of its payments to a status its current one
// allows (the database's enforced moves, from the status catalogue), within
// the moves the caller offers; some need a reason, kept in the history. The
// answer is always the invoice.
export interface StatusMove {
    // What is moved, for the title ("SAAS-2026-0001", "bKash ৳500").
    subject: string;
    entity: string;
    from: string;
    // The statuses offered here, of those the catalogue allows.
    offered: string[];
    // The statuses that need a reason; those that end something for good.
    reasonFor: string[];
    final: string[];
    url: string;
}

const emit = defineEmits<{ changed: [invoice: SaasInvoice] }>();
const { t } = useLocale();
const { nextStatuses } = useStatusCatalogue();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const { busy, write } = useRecordWrite(invoiceOf, (invoice) =>
    emit('changed', invoice),
);
const move = ref<StatusMove>();
const status = ref('');
const reason = ref('');

const options = computed(() =>
    move.value
        ? nextStatuses(move.value.entity, move.value.from).filter((option) =>
              move.value!.offered.includes(option.code),
          )
        : [],
);
const needsReason = computed(
    () => move.value?.reasonFor.includes(status.value) ?? false,
);
const final = computed(() => move.value?.final.includes(status.value) ?? false);

function open(next: StatusMove, preferred?: string): void {
    move.value = next;
    status.value =
        options.value.find((option) => option.code === preferred)?.code ??
        options.value[0]?.code ??
        '';
    reason.value = '';
    clear();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    clear();
    if (!move.value || !status.value) {
        return;
    }
    const saved = await write(
        move.value.url,
        { status: status.value, reason: reason.value.trim() || null },
        t('saas_invoices.status_changed'),
        {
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
        title-id="saas-status-title"
        :title="t('saas_invoices.change_status')"
        :description="move?.subject"
    >
        <form
            v-if="move"
            ref="form"
            class="grid gap-4"
            novalidate
            @submit.prevent="submit"
        >
            <p v-if="!options.length" class="text-sm text-ink-muted">
                {{ t('subscriptions.no_next_status') }}
            </p>
            <template v-else>
                <FormField
                    v-slot="{ control }"
                    :label="t('subscriptions.new_status')"
                    :error="errors.status ?? errors.amount ?? errors.invoice"
                    required
                >
                    <NativeSelect
                        v-bind="control"
                        v-model="status"
                        class="w-full"
                    >
                        <option
                            v-for="option in options"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </FormField>
                <FormField
                    v-slot="{ control }"
                    :label="t('saas_invoices.reason')"
                    :hint="t('saas_invoices.reason_hint')"
                    :error="errors.reason"
                    :required="needsReason"
                >
                    <UiTextarea
                        v-bind="control"
                        v-model="reason"
                        rows="3"
                        maxlength="500"
                        class="w-full"
                    />
                </FormField>
                <p v-if="final" role="note" class="text-field-hint text-danger">
                    {{ t('saas_invoices.final_note') }}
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
                    v-if="options.length"
                    type="submit"
                    class="ui-button"
                    :class="
                        final
                            ? 'border-danger text-danger'
                            : 'ui-button-primary'
                    "
                    :disabled="busy || !status"
                >
                    {{ t('saas_invoices.change_status') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
