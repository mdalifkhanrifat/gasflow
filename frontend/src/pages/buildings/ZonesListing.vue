<script setup lang="ts">
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { buildingsUrl, type PipelineZone } from './buildings';
import SetupViews from './SetupViews.vue';

// The pipeline zones of a building: added, changed or deleted (the API
// refuses while a zone has open setup tasks).
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const changes = useTemplateRef('changes');
const name = ref('');
const manages = ref(false);
const url = `${buildingsUrl}/${props.building}/pipeline-zones`;

watchEffect(() => {
    document.title =
        [t('setup.zones_view'), name.value].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

const columns = computed<TableColumn<PipelineZone>[]>(() => [
    {
        key: 'code',
        label: t('setup.zone_code'),
        value: (row) => row.code,
        sortable: true,
    },
    {
        key: 'name',
        label: t('setup.zone_name'),
        value: (row) => row.name,
        sortable: true,
    },
    {
        key: 'description',
        label: t('setup.zone_description'),
        value: (row) => row.description ?? '',
    },
]);

const source = useWholeListSource<PipelineZone>(
    url,
    () => columns.value,
    (meta) => {
        manages.value = meta.manages === true;
    },
);

function zoneFields(row?: PipelineZone): RecordCreateDefinition['fields'] {
    return [
        {
            name: 'code',
            label: t('setup.zone_code'),
            hint: t('setup.zone_code_hint'),
            defaultValue: row?.code,
        },
        {
            name: 'name',
            label: t('setup.zone_name'),
            defaultValue: row?.name,
        },
        {
            name: 'description',
            label: t('setup.zone_description'),
            defaultValue: row?.description ?? '',
            optional: true,
        },
    ];
}

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    manages.value
        ? {
              label: t('setup.add_zone'),
              description: name.value,
              fields: zoneFields(),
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
        export-filename="pipeline-zones.csv"
        :title="t('navigation.setup')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
    >
        <template #intro>
            <SetupViews
                :building="props.building"
                current="zones"
                @loaded="name = $event"
            />
        </template>
        <template #row-actions="{ row }">
            <RecordChangeButtons
                v-if="manages"
                :record="row.code"
                :only="['edit', 'remove']"
                @edit="
                    changes?.edit({
                        url: `${url}/${row.id}`,
                        label: t('setup.edit_zone'),
                        record: row.code,
                        fields: zoneFields(row),
                    })
                "
                @remove="
                    changes?.remove({
                        url: `${url}/${row.id}`,
                        title: t('setup.delete_zone_title'),
                        message: t('setup.delete_zone_message').replace(
                            '{zone}',
                            row.code,
                        ),
                        done: t('setup.zone_deleted'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="source.refresh()" />
</template>
