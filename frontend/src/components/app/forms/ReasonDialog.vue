<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiTextarea from '@/components/ui/UiTextarea.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';

// Any action that needs a written reason, kept in the record's history
// (restore from the recycle bin, …): the caller names the action, the
// endpoint and the toast; the dialog sends { reason } and emits `done`.
export interface ReasonAction {
    title: string;
    // What it is done to, shown under the title.
    subject: string;
    confirm: string;
    done: string;
    url: string;
    method?: 'POST' | 'PUT';
}

const emit = defineEmits<{ done: [] }>();
const { t } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
// The answer may be empty (204), so success is told by `changed`.
let sent = false;
const { busy, write } = useRecordWrite(
    () => null,
    () => {
        sent = true;
        emit('done');
    },
);
const action = ref<ReasonAction>();
const reason = ref('');

function open(next: ReasonAction): void {
    action.value = next;
    reason.value = '';
    clear();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    clear();
    if (!action.value) {
        return;
    }
    sent = false;
    await write(
        action.value.url,
        { reason: reason.value.trim() },
        action.value.done,
        {
            method: action.value.method ?? 'POST',
            onInvalid: (error) => {
                fromApi(error);
                void focusFirstError(form.value);
            },
        },
    );
    if (sent) {
        dialog.value?.close();
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="reason-dialog-title"
        :title="action?.title ?? ''"
        :description="action?.subject"
    >
        <form
            v-if="action"
            ref="form"
            class="grid gap-4"
            novalidate
            @submit.prevent="submit"
        >
            <FormField
                v-slot="{ control }"
                :label="t('reason_dialog.reason')"
                :hint="t('reason_dialog.reason_hint')"
                :error="errors.reason ?? errors.lifecycle"
                required
            >
                <UiTextarea
                    v-bind="control"
                    v-model="reason"
                    rows="3"
                    maxlength="500"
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
                    :disabled="busy || !reason.trim()"
                >
                    {{ action.confirm }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
