<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import { useLocale } from '@/composables/useLocale';

// Asks before an action that is hard to undo (suspend, revoke). `ask()`
// resolves true when the user confirms, false when they cancel or close.
defineProps<{ titleId: string }>();
const { t } = useLocale();
const dialog = useTemplateRef('dialog');
const title = ref('');
const message = ref('');
const confirmLabel = ref('');
const danger = ref(false);
let answer: ((confirmed: boolean) => void) | undefined;

function ask(options: {
    title: string;
    message: string;
    confirm: string;
    danger?: boolean;
}): Promise<boolean> {
    title.value = options.title;
    message.value = options.message;
    confirmLabel.value = options.confirm;
    danger.value = options.danger ?? false;
    dialog.value?.open();
    return new Promise((resolve) => {
        answer = resolve;
    });
}

function settle(confirmed: boolean): void {
    answer?.(confirmed);
    answer = undefined;
    dialog.value?.close();
}

defineExpose({ ask });
</script>

<template>
    <FormDialog
        ref="dialog"
        :title-id="titleId"
        :title="title"
        :description="message"
        @close="settle(false)"
    >
        <div class="flex flex-wrap justify-end gap-2">
            <button type="button" class="ui-button" @click="settle(false)">
                {{ t('module.cancel') }}
            </button>
            <button
                type="button"
                class="ui-button"
                :class="
                    danger ? 'border-danger text-danger' : 'ui-button-primary'
                "
                @click="settle(true)"
            >
                {{ confirmLabel }}
            </button>
        </div>
    </FormDialog>
</template>
