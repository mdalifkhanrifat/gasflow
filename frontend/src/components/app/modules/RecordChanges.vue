<script setup lang="ts">
// The dialogs behind a list's own writes: a page gives ModuleListing the
// buttons (RecordChangeButtons) and calls edit(), changeStatus() or remove()
// here; `changed` tells it to reload. The server checks every write again and
// its message is shown.
import { nextTick, ref, useTemplateRef } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from './RecordCreateDialog.vue';

const emit = defineEmits<{ changed: [] }>();
const { t } = useLocale();
const { notify } = useToast();
const { statusOptions } = useStatusCatalogue();
const dialog = useTemplateRef('dialog');
const confirm = useTemplateRef('confirm');
const definition = ref<RecordCreateDefinition>();
const removing = ref(false);

async function open(next: RecordCreateDefinition): Promise<void> {
    definition.value = next;
    await nextTick();
    await dialog.value?.open();
}

function changed(message: string): void {
    notify(message);
    emit('changed');
}

// PUT url with every field: one left empty is cleared.
function edit(options: {
    url: string;
    label: string;
    record: string;
    fields: RecordCreateDefinition['fields'];
}): void {
    void open({
        label: options.label,
        description: options.record,
        layout: 'sheet',
        fields: options.fields,
        save: async (values) => {
            await writeJson(options.url, {
                ...Object.fromEntries(
                    options.fields.map(({ name }) => [name, null]),
                ),
                ...values,
            });
        },
    });
}

// PUT url/status with another status of the entity (of `codes`, when the API
// takes fewer than the catalogue has).
function changeStatus(options: {
    url: string;
    record: string;
    entity: string;
    current: string;
    codes?: readonly string[];
    hint?: string;
}): void {
    const choices = statusOptions(options.entity)
        .filter(
            ({ code }) =>
                code !== options.current &&
                (options.codes?.includes(code) ?? true),
        )
        .map(({ code, label }) => ({ value: code, label }));
    void open({
        label: t('module.change_status'),
        description: options.record,
        fields: [
            {
                name: 'status',
                label: t('module.new_status'),
                hint: options.hint,
                defaultValue: choices[0]?.value,
                options: choices,
            },
        ],
        save: async (values) => {
            await writeJson(`${options.url}/status`, values);
        },
    });
}

async function remove(options: {
    url: string;
    title: string;
    message: string;
    done: string;
}): Promise<void> {
    if (
        removing.value ||
        !(await confirm.value?.ask({
            title: options.title,
            message: options.message,
            confirm: t('module.delete'),
            danger: true,
        }))
    ) {
        return;
    }
    removing.value = true;
    try {
        await writeJson(options.url, {}, 'DELETE');
        changed(options.done);
    } catch (error) {
        notify(
            (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed'),
            'danger',
        );
    } finally {
        removing.value = false;
    }
}

defineExpose({ edit, changeStatus, remove });
</script>

<template>
    <RecordCreateDialog
        v-if="definition"
        ref="dialog"
        title-id="record-change-title"
        :definition="definition"
        @created="changed(t('module.saved'))"
    />
    <ConfirmDialog ref="confirm" title-id="record-confirm-title" />
</template>
