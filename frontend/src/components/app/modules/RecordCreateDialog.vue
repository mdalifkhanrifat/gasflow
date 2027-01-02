<script lang="ts">
import type { SearchOption } from '@/components/app/forms/SearchSelect.vue';

export interface RecordCreateDefinition {
    label: string;
    // Use a sheet for longer forms.
    layout?: 'dialog' | 'sheet';
    // Shown under the title; preview pages say their changes stay local.
    description?: string;
    fields: readonly {
        name: string;
        label: string;
        type?:
            | 'text'
            | 'email'
            | 'month'
            | 'date'
            | 'datetime-local'
            | 'number';
        defaultValue?: string;
        options?: readonly { value: string; label: string }[];
        // Options found as the user types, for a list too long to send whole.
        search?: (text: string) => Promise<readonly SearchOption[]>;
        // Texts to choose from; another may be typed.
        suggestions?: readonly string[];
        min?: number | string;
        step?: number;
        // Left empty, the field is not sent.
        optional?: boolean;
        hint?: string;
        // Several lines of text, at most this many characters.
        long?: number;
    }[];
    // Field name => message for checks the page makes, such as duplicates.
    // A server save is async; its 422 shows on the fields it names.
    save: (
        values: Record<string, string>,
    ) => Record<string, string> | void | Promise<Record<string, string> | void>;
}
</script>

<script setup lang="ts">
import SearchSelect from '@/components/app/forms/SearchSelect.vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import UiTextarea from '@/components/ui/UiTextarea.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';

// A page that also edits with it (defaults taken from the record) gives its
// second dialog another titleId.
const props = withDefaults(
    defineProps<{ definition: RecordCreateDefinition; titleId?: string }>(),
    { titleId: 'module-create-title' },
);
const emit = defineEmits<{ created: [] }>();
const { t } = useLocale();
const dialog = useTemplateRef('dialog');
const draft = ref<Record<string, string | number>>({});
const { errors, clear, set, fromApi, focusFirstError } = useFormErrors();
const { notify } = useToast();
const form = useTemplateRef('form');
const busy = ref(false);
const values = computed(() =>
    Object.fromEntries(
        props.definition.fields.map(({ name }) => [
            name,
            String(draft.value[name] ?? '').trim(),
        ]),
    ),
);
// Messages about the record itself, not a field of this form.
const otherErrors = computed(() =>
    Object.entries(errors.value)
        .filter(([name]) =>
            props.definition.fields.every((field) => field.name !== name),
        )
        .map(([, message]) => message),
);
const canSubmit = computed(
    () =>
        !busy.value &&
        props.definition.fields.every(
            ({ name, optional }) => optional || !!values.value[name],
        ),
);

async function open(): Promise<void> {
    draft.value = Object.fromEntries(
        props.definition.fields.map(({ name, defaultValue }) => [
            name,
            defaultValue ?? '',
        ]),
    );
    clear();
    await nextTick();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    if (!canSubmit.value) {
        return;
    }
    clear();
    for (const { name, type } of props.definition.fields) {
        if (
            type === 'month' &&
            !/^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(values.value[name])
        ) {
            set(name, t('module.invalid_month'));
        }
    }
    if (!Object.keys(errors.value).length) {
        busy.value = true;
        try {
            const sent = Object.fromEntries(
                Object.entries(values.value).filter(
                    ([, value]) => value !== '',
                ),
            );
            for (const [field, message] of Object.entries(
                (await props.definition.save(sent)) ?? {},
            )) {
                set(field, message);
            }
        } catch (error) {
            if (!fromApi(error)) {
                notify(t('module.save_failed'), 'danger');
                return;
            }
        } finally {
            busy.value = false;
        }
    }
    if (Object.keys(errors.value).length) {
        void focusFirstError(form.value);
        return;
    }
    dialog.value?.close();
    emit('created');
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        :title-id="titleId"
        :title="definition.label"
        :layout="definition.layout"
        :description="definition.description ?? t('module.preview_changes')"
    >
        <form ref="form" class="grid gap-4" @submit.prevent="submit">
            <FormField
                v-for="(field, index) in definition.fields"
                :key="field.name"
                v-slot="{ control }"
                :label="field.label"
                :hint="field.hint"
                :error="errors[field.name]"
                :required="!field.optional"
            >
                <SearchSelect
                    v-if="field.search"
                    v-bind="control"
                    :name="field.name"
                    :model-value="String(draft[field.name] ?? '')"
                    :search="field.search"
                    :autofocus="index === 0"
                    @update:model-value="draft[field.name] = $event"
                />
                <NativeSelect
                    v-else-if="field.options"
                    v-bind="control"
                    class="w-full"
                    :name="field.name"
                    :model-value="String(draft[field.name] ?? '')"
                    :autofocus="index === 0"
                    @update:model-value="draft[field.name] = $event"
                >
                    <option
                        v-for="option in field.options"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </NativeSelect>
                <UiTextarea
                    v-else-if="field.long"
                    v-bind="control"
                    class="w-full"
                    rows="4"
                    :name="field.name"
                    :model-value="String(draft[field.name] ?? '')"
                    :maxlength="field.long"
                    :autofocus="index === 0"
                    @update:model-value="draft[field.name] = $event ?? ''"
                />
                <UiInput
                    v-else
                    v-bind="control"
                    v-model="draft[field.name]"
                    class="w-full"
                    :name="field.name"
                    :type="field.type ?? 'text'"
                    :min="field.min"
                    :step="field.step"
                    :placeholder="
                        field.type === 'month' ? 'YYYY-MM' : undefined
                    "
                    :autofocus="index === 0"
                    maxlength="120"
                    :list="
                        field.suggestions?.length
                            ? `suggested-${field.name}`
                            : undefined
                    "
                />
                <datalist
                    v-if="field.suggestions?.length"
                    :id="`suggested-${field.name}`"
                >
                    <option
                        v-for="text in field.suggestions"
                        :key="text"
                        :value="text"
                    ></option>
                </datalist>
            </FormField>
            <ul
                v-if="otherErrors.length"
                role="alert"
                class="grid gap-1 text-sm text-danger"
            >
                <li v-for="message in otherErrors" :key="message">
                    {{ message }}
                </li>
            </ul>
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
                    :disabled="!canSubmit"
                >
                    {{ t('module.save') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
