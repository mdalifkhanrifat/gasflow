<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import UiTextarea from '@/components/ui/UiTextarea.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import {
    eventLabel,
    type MessageText,
    messageTextUrl,
    type Placeholder,
} from '../billing/messages/messages';
import MessagePreview from './MessagePreview.vue';

// The organization's own text of one message: the placeholders it may use,
// and how it looks to a customer while it is written.
const emit = defineEmits<{ changed: [text: MessageText] }>();
const { t } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const text = ref<MessageText>();
const draft = ref({ subject: '', body: '' });

const title = computed(() =>
    text.value
        ? [
              t(eventLabel(text.value.event)),
              t(`message.channel.${text.value.channel}`),
              t(`organizations.locale.${text.value.locale}`),
          ].join(' · ')
        : '',
);
const shown = computed(() => text.value && { ...text.value, ...draft.value });

const { busy, write } = useRecordWrite(
    (payload) => (payload as { data: MessageText }).data,
    (saved) => {
        emit('changed', saved);
        dialog.value?.close();
    },
);

async function open(chosen: MessageText): Promise<void> {
    text.value = chosen;
    draft.value = { subject: chosen.subject ?? '', body: chosen.body };
    clear();
    await nextTick();
    dialog.value?.open();
}
defineExpose({ open });

// Adds a placeholder where the cursor is.
async function insert(name: Placeholder): Promise<void> {
    const area = form.value?.querySelector('textarea');
    if (!area) {
        return;
    }
    const word = `{${name}}`;
    const { selectionStart: from, selectionEnd: to } = area;
    const { body } = draft.value;
    draft.value.body = body.slice(0, from) + word + body.slice(to);
    await nextTick();
    area.focus();
    area.setSelectionRange(from + word.length, from + word.length);
}

async function submit(): Promise<void> {
    if (!text.value || busy.value) {
        return;
    }
    clear();
    const { subject, body } = draft.value;
    await write(
        messageTextUrl(text.value),
        text.value.channel === 'email' ? { subject, body } : { body },
        t('module.saved'),
        {
            onInvalid: (error) => {
                fromApi(error);
                void focusFirstError(form.value);
            },
        },
    );
}
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="message-text-title"
        :title="title"
        layout="sheet"
    >
        <form
            v-if="text && shown"
            ref="form"
            class="grid gap-4"
            novalidate
            @submit.prevent="submit"
        >
            <FormField
                v-if="text.channel === 'email'"
                v-slot="{ control }"
                :label="t('message.subject')"
                :error="errors.subject"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="draft.subject"
                    name="subject"
                    maxlength="100"
                />
            </FormField>
            <FormField
                v-slot="{ control }"
                :label="t('message.body')"
                :error="errors.body"
                required
            >
                <UiTextarea
                    v-bind="control"
                    v-model="draft.body"
                    name="body"
                    rows="6"
                    :lang="text.locale"
                    :maxlength="text.channel === 'email' ? 1000 : 300"
                />
            </FormField>
            <div>
                <p class="text-field-hint text-ink-muted">
                    {{ t('message.insert') }}
                </p>
                <div class="mt-2 flex flex-wrap gap-2">
                    <button
                        v-for="(_, name) in text.samples"
                        :key="name"
                        type="button"
                        class="ui-button"
                        @click="insert(name)"
                    >
                        {{ t(`message.field.${name}`) }}
                    </button>
                </div>
            </div>
            <div>
                <h3 class="text-field-label font-medium text-ink">
                    {{ t('message.preview') }}
                </h3>
                <MessagePreview class="mt-1.5" :text="shown" />
            </div>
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
                    :disabled="busy"
                >
                    {{ t('module.save') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
