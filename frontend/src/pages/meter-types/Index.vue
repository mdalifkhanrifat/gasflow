<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { type MeterType, meterTypesUrl, translatedFrom } from './meterTypes';

// The meter type catalogue (D80, platform.catalogue.manage): add a type,
// change its names, switch it off and on. The type main is retained and
// only renamed; the server checks every write again.
const { t, locale } = useLocale();
const { notify } = useToast();
const changes = useTemplateRef('changes');
const editDialog = useTemplateRef('editDialog');
const editing = ref<RecordCreateDefinition>();

watchEffect(() => {
    document.title = t('meter_types.title') + ' - GasFlow';
});

function nameOf(row: MeterType): string {
    return row.name[locale.value] ?? row.name.en ?? row.code;
}

const columns = computed<TableColumn<MeterType>[]>(() => [
    {
        key: 'name',
        label: t('meter_types.name'),
        value: nameOf,
        sortable: true,
    },
    {
        key: 'code',
        label: t('meter_types.code'),
        value: (row) => row.code,
        sortable: true,
    },
    {
        key: 'description',
        label: t('meter_types.description'),
        value: (row) =>
            row.description[locale.value] ?? row.description.en ?? '',
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'meter_type_catalog',
        sortable: true,
    },
]);
const source = useWholeListSource<MeterType>(
    meterTypesUrl,
    () => columns.value,
);

// The name and description fields; another language that only repeats
// English starts empty.
function textFields(row?: MeterType): RecordCreateDefinition['fields'] {
    const other = (text: string | null | undefined, english: string) =>
        text && text !== english ? text : '';
    const name = row?.name.en ?? '';
    const description = row?.description.en ?? '';
    return [
        {
            name: 'name.en',
            label: t('meter_types.name_in.en'),
            defaultValue: name,
        },
        {
            name: 'name.bn',
            label: t('meter_types.name_in.bn'),
            defaultValue: other(row?.name.bn, name),
            optional: true,
        },
        {
            name: 'description.en',
            label: t('meter_types.description_in.en'),
            defaultValue: description,
            optional: true,
        },
        {
            name: 'description.bn',
            label: t('meter_types.description_in.bn'),
            defaultValue: other(row?.description.bn, description),
            optional: true,
        },
    ];
}

const createRecord = computed<RecordCreateDefinition>(() => ({
    label: t('meter_types.add'),
    description: t('meter_types.add_description'),
    layout: 'sheet',
    fields: [
        {
            name: 'code',
            label: t('meter_types.code'),
            hint: t('meter_types.code_hint'),
        },
        ...textFields(),
    ],
    save: async (values) => {
        await writeJson(
            meterTypesUrl,
            {
                code: values.code,
                name: translatedFrom(values, 'name'),
                description: translatedFrom(values, 'description'),
            },
            'POST',
        );
        await source.refresh();
    },
}));

async function edit(row: MeterType): Promise<void> {
    editing.value = {
        label: t('meter_types.edit'),
        description: nameOf(row),
        layout: 'sheet',
        fields: textFields(row),
        save: async (values) => {
            await writeJson(`${meterTypesUrl}/${row.code}`, {
                name: translatedFrom(values, 'name'),
                description: translatedFrom(values, 'description'),
            });
        },
    };
    await nextTick();
    await editDialog.value?.open();
}

async function edited(): Promise<void> {
    notify(t('module.saved'));
    await source.refresh();
}
</script>

<template>
    <ModuleListing
        export-filename="meter-types.csv"
        :title="t('meter_types.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.code"
        :row-label="nameOf"
        :create-record="createRecord"
    >
        <template #intro>
            <p class="text-sm text-ink-muted">{{ t('meter_types.intro') }}</p>
        </template>
        <template #row-actions="{ row }">
            <RecordChangeButtons
                :record="nameOf(row)"
                :only="row.is_retained ? ['edit'] : ['edit', 'status']"
                @edit="edit(row)"
                @status="
                    changes?.changeStatus({
                        url: `${meterTypesUrl}/${row.code}`,
                        record: nameOf(row),
                        entity: 'meter_type_catalog',
                        current: row.status,
                        codes: ['active', 'inactive'],
                        hint: t('meter_types.status_hint'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <RecordCreateDialog
        v-if="editing"
        ref="editDialog"
        title-id="meter-type-edit-title"
        :definition="editing"
        @created="edited"
    />
    <RecordChanges ref="changes" @changed="source.refresh()" />
</template>
