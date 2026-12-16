<script setup lang="ts">
import { computed, ref, useTemplateRef, watch, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import type { SearchOption } from '@/components/app/forms/SearchSelect.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatDate } from '@/lib/format';
import {
    buildingsUrl,
    openSetupStatuses,
    type PipelineZone,
    type SetupArea,
    type SetupTask,
} from './buildings';
import SetupViews from './SetupViews.vue';

// The setup tasks of a building, soonest due first. An open task is changed
// or moved on as the database's transitions allow; completing one stamps
// when and by whom.
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const { nextStatuses } = useStatusCatalogue();
const changes = useTemplateRef('changes');
const name = ref('');
const manages = ref(false);
const areas = ref<SetupArea[]>([]);
const zones = ref<PipelineZone[]>([]);
const url = `${buildingsUrl}/${props.building}/setup-tasks`;
const entity = 'building_setup_tasks';

watchEffect(() => {
    document.title =
        [t('setup.tasks_view'), name.value].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

const areaName = (area: SetupArea): string =>
    area.name?.[locale.value] ?? area.name?.en ?? area.code;

const columns = computed<TableColumn<SetupTask>[]>(() => [
    {
        key: 'title',
        label: t('setup.task'),
        value: (row) => row.title,
        sortable: true,
    },
    {
        key: 'area',
        label: t('setup.area'),
        value: (row) => areaName(row.area),
        sortable: true,
    },
    {
        key: 'zone',
        label: t('setup.zone_name'),
        value: (row) => row.zone?.code ?? '',
        sortable: true,
    },
    {
        key: 'assignee',
        label: t('setup.assignee'),
        value: (row) => row.assignee?.name ?? '',
        sortable: true,
    },
    {
        key: 'due_date',
        label: t('setup.due_date'),
        value: (row) => row.due_date ?? '',
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: entity,
        sortable: true,
    },
    {
        key: 'completed',
        label: t('setup.completed'),
        value: (row) =>
            row.completed_at
                ? [
                      formatDate(row.completed_at, locale.value, true),
                      row.completed_by?.name,
                  ]
                      .filter(Boolean)
                      .join(' - ')
                : '',
    },
]);

const source = useWholeListSource<SetupTask>(
    url,
    () => columns.value,
    (meta) => {
        manages.value = meta.manages === true;
        areas.value = (meta.areas as SetupArea[] | undefined) ?? [];
    },
);

// The zones to plan by, read only for someone who writes tasks.
watch(manages, async (value) => {
    if (!value) {
        return;
    }
    const payload = (await readJson(
        `${buildingsUrl}/${props.building}/pipeline-zones`,
    )) as { data: PipelineZone[] };
    zones.value = payload.data;
});

// The people to give a task to, as the user searches them: "no one" first,
// and a task's own assignee kept even when the search does not find them.
function findAssignees(current?: SetupTask['assignee']) {
    return async (text: string): Promise<SearchOption[]> => {
        const query = new URLSearchParams(text ? { search: text } : {});
        const payload = (await readJson(
            `${buildingsUrl}/${props.building}/setup-assignees?${query}`,
        )) as { data: { id: string; name: string }[] };
        const found = payload.data.map(({ id, name: person }) => ({
            value: id,
            label: person,
        }));
        const kept =
            current && !found.some(({ value }) => value === current.id)
                ? [{ value: current.id, label: current.name }]
                : [];
        return [{ value: '', label: t('setup.nobody') }, ...kept, ...found];
    };
}

function taskFields(row?: SetupTask): RecordCreateDefinition['fields'] {
    return [
        {
            name: 'title',
            label: t('setup.task'),
            defaultValue: row?.title,
        },
        {
            name: 'area',
            label: t('setup.area'),
            defaultValue: row?.area.code ?? areas.value[0]?.code,
            options: areas.value.map((area) => ({
                value: area.code,
                label: areaName(area),
            })),
        },
        {
            name: 'pipeline_zone',
            label: t('setup.zone_name'),
            defaultValue: row?.zone ? String(row.zone.id) : '',
            optional: true,
            options: [
                { value: '', label: t('setup.no_zone') },
                ...zones.value.map((zone) => ({
                    value: String(zone.id),
                    label: `${zone.code} - ${zone.name}`,
                })),
            ],
        },
        {
            name: 'assignee',
            label: t('setup.assignee'),
            defaultValue: row?.assignee?.id ?? '',
            optional: true,
            search: findAssignees(row?.assignee),
        },
        {
            name: 'due_date',
            label: t('setup.due_date'),
            type: 'date',
            defaultValue: row?.due_date ?? '',
            optional: true,
        },
        {
            name: 'notes',
            label: t('setup.notes'),
            defaultValue: row?.notes ?? '',
            optional: true,
        },
    ];
}

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    manages.value && areas.value.length
        ? {
              label: t('setup.add_task'),
              description: name.value,
              layout: 'sheet',
              fields: taskFields(),
              save: async (values) => {
                  await writeJson(url, values, 'POST');
                  await source.refresh();
              },
          }
        : undefined,
);
</script>

<template>
    <ModuleListing
        export-filename="setup-tasks.csv"
        :title="t('navigation.setup')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
    >
        <template #intro>
            <SetupViews
                :building="props.building"
                current="tasks"
                @loaded="name = $event"
            />
        </template>
        <template #row-actions="{ row }">
            <RecordChangeButtons
                v-if="manages && openSetupStatuses.includes(row.status)"
                :record="row.title"
                :only="['edit', 'status']"
                @edit="
                    changes?.edit({
                        url: `${url}/${row.id}`,
                        label: t('setup.edit_task'),
                        record: row.title,
                        fields: taskFields(row),
                    })
                "
                @status="
                    changes?.changeStatus({
                        url: `${url}/${row.id}`,
                        record: row.title,
                        entity,
                        current: row.status,
                        codes: nextStatuses(entity, row.status).map(
                            ({ code }) => code,
                        ),
                        hint: t('setup.status_hint'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="source.refresh()" />
</template>
