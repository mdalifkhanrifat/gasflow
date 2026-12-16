<script setup lang="ts">
import { CalendarX2, Pencil } from '@lucide/vue';
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { buildingsUrl, type Ownership } from './buildings';
import OwnershipViews from './OwnershipViews.vue';

// The owners of a building, now and before. An owner is added with a share
// and a start; afterwards only the name and phone are corrected, and the
// ownership ends once (valid_to). Who manages it comes from meta.manages.
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const changes = useTemplateRef('changes');
const name = ref('');
const manages = ref(false);
const url = `${buildingsUrl}/${props.building}/ownerships`;

watchEffect(() => {
    document.title =
        [t('ownership.owners_view'), name.value].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

const columns = computed<TableColumn<Ownership>[]>(() => [
    {
        key: 'owner_name',
        label: t('ownership.owner_name'),
        value: (row) => row.owner_name,
        sortable: true,
    },
    {
        key: 'contact_phone',
        label: t('ownership.contact_phone'),
        value: (row) => row.contact_phone ?? '',
    },
    {
        key: 'ownership_share',
        label: t('ownership.share'),
        value: (row) => row.ownership_share ?? '',
        type: 'number',
        sortable: true,
    },
    {
        key: 'valid_from',
        label: t('ownership.valid_from'),
        value: (row) => row.valid_from,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'valid_to',
        label: t('ownership.valid_to'),
        value: (row) => row.valid_to ?? '',
        type: 'date',
        includeYear: true,
        sortable: true,
    },
]);

const source = useWholeListSource<Ownership>(
    url,
    () => columns.value,
    (meta) => {
        manages.value = meta.manages === true;
    },
);

const today = (): string => new Date().toLocaleDateString('sv');

function detailFields(row?: Ownership): RecordCreateDefinition['fields'] {
    return [
        {
            name: 'owner_name',
            label: t('ownership.owner_name'),
            defaultValue: row?.owner_name,
        },
        {
            name: 'contact_phone',
            label: t('ownership.contact_phone'),
            defaultValue: row?.contact_phone ?? '',
            optional: true,
        },
    ];
}

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    manages.value
        ? {
              label: t('ownership.add_owner'),
              description: name.value,
              layout: 'sheet',
              fields: [
                  ...detailFields(),
                  {
                      name: 'ownership_share',
                      label: t('ownership.share'),
                      hint: t('ownership.share_hint'),
                      type: 'number',
                      min: 0,
                      step: 0.0001,
                      optional: true,
                  },
                  {
                      name: 'valid_from',
                      label: t('ownership.valid_from'),
                      type: 'date',
                      defaultValue: today(),
                  },
                  {
                      name: 'valid_to',
                      label: t('ownership.valid_to'),
                      type: 'date',
                      optional: true,
                  },
              ],
              save: async (values) => {
                  await writeJson(url, values, 'POST');
                  await source.refresh();
              },
          }
        : undefined,
);

function correct(row: Ownership): void {
    changes.value?.edit({
        url: `${url}/${row.id}`,
        label: t('ownership.correct_owner'),
        record: row.owner_name,
        fields: detailFields(row),
    });
}

function end(row: Ownership): void {
    changes.value?.edit({
        url: `${url}/${row.id}/end`,
        label: t('ownership.end_owner'),
        record: row.owner_name,
        fields: [
            {
                name: 'valid_to',
                label: t('ownership.valid_to'),
                hint: t('ownership.end_hint'),
                type: 'date',
                min: row.valid_from,
                defaultValue: today(),
            },
        ],
    });
}
</script>

<template>
    <ModuleListing
        export-filename="owners.csv"
        :title="t('navigation.ownerships')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
    >
        <template #intro>
            <OwnershipViews
                :building="props.building"
                current="owners"
                @loaded="name = $event"
            />
        </template>
        <template #row-actions="{ row }">
            <template v-if="manages">
                <button
                    type="button"
                    class="table-action"
                    :title="t('ownership.correct_owner')"
                    :aria-label="
                        t('ownership.correct_owner') + ': ' + row.owner_name
                    "
                    @click="correct(row)"
                >
                    <Pencil />
                </button>
                <button
                    v-if="!row.valid_to"
                    type="button"
                    class="table-action"
                    :title="t('ownership.end_owner')"
                    :aria-label="
                        t('ownership.end_owner') + ': ' + row.owner_name
                    "
                    @click="end(row)"
                >
                    <CalendarX2 />
                </button>
            </template>
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="source.refresh()" />
</template>
