<script setup lang="ts">
import { ArrowLeft, DoorOpen } from '@lucide/vue';
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { type Building, buildingsUrl, type Flat } from './buildings';

// The flats of one building (D80-6C), opened from the Buildings page. Read
// with flat.view there; whether the user writes them comes with the building
// (meta.manages_flats), as a building role counts only in its own building.
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const { can } = useCan();
const listing = useTemplateRef('listing');
const changes = useTemplateRef('changes');
const record = ref<Building>();
const manages = ref(false);
const url = `${buildingsUrl}/${props.building}`;
const flatsUrl = `${url}/flats`;

watchEffect(() => {
    document.title =
        [t('flats.title'), record.value?.name].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

async function loadBuilding(): Promise<void> {
    try {
        const answer = (await readJson(url)) as {
            data: Building;
            meta: { manages_flats: boolean };
        };
        record.value = answer.data;
        manages.value = answer.meta.manages_flats;
    } catch {
        // The list below says that the building cannot be opened.
    }
}
void loadBuilding();

const source = serverTableSource(flatsUrl, (item) => item as Flat);

const columns = computed<TableColumn<Flat>[]>(() => [
    {
        key: 'code',
        label: t('flats.code'),
        value: (row) => row.code,
        sortable: true,
    },
    {
        key: 'floor_label',
        label: t('flats.floor'),
        value: (row) => row.floor_label ?? '',
        sortable: true,
    },
    {
        key: 'area_sqft',
        label: t('flats.area'),
        value: (row) => row.area_sqft ?? '',
        type: 'number',
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'flats',
        sortable: true,
    },
]);

// The form of a new flat, or of the given one.
function flatFields(row?: Flat): RecordCreateDefinition['fields'] {
    return [
        {
            name: 'code',
            label: t('flats.code'),
            hint: t('flats.code_hint'),
            defaultValue: row?.code,
        },
        {
            name: 'floor_label',
            label: t('flats.floor'),
            defaultValue: row?.floor_label ?? '',
            optional: true,
        },
        {
            name: 'area_sqft',
            label: t('flats.area'),
            type: 'number',
            min: 1,
            step: 0.01,
            defaultValue: row?.area_sqft ?? '',
            optional: true,
        },
    ];
}

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    manages.value
        ? {
              label: t('flats.add'),
              description: record.value?.name,
              fields: flatFields(),
              save: async (values) => {
                  await writeJson(flatsUrl, values, 'POST');
              },
          }
        : undefined,
);
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="flats.csv"
        :title="t('flats.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
    >
        <template #intro>
            <div class="flex flex-wrap items-center gap-3">
                <RouterLink :to="{ name: 'buildings' }" class="ui-button">
                    <ArrowLeft />
                    {{ t('buildings.title') }}
                </RouterLink>
                <p v-if="record" class="text-sm text-ink-muted">
                    {{ record.name }} ({{ record.code }})
                </p>
            </div>
        </template>
        <template #row-actions="{ row }">
            <RouterLink
                v-if="can('occupancy.view')"
                :to="{
                    name: 'flat-occupancy',
                    params: { building: props.building, flat: row.id },
                }"
                class="table-action"
                :title="t('occupancy.title')"
                :aria-label="t('occupancy.title') + ': ' + row.code"
            >
                <DoorOpen />
            </RouterLink>
            <RecordChangeButtons
                v-if="manages"
                :record="row.code"
                @edit="
                    changes?.edit({
                        url: `${flatsUrl}/${row.id}`,
                        label: t('flats.edit'),
                        record: row.code,
                        fields: flatFields(row),
                    })
                "
                @status="
                    changes?.changeStatus({
                        url: `${flatsUrl}/${row.id}`,
                        record: row.code,
                        entity: 'flats',
                        current: row.status,
                    })
                "
                @remove="
                    changes?.remove({
                        url: `${flatsUrl}/${row.id}`,
                        title: t('flats.delete_title'),
                        message: t('flats.delete_message').replace(
                            '{flat}',
                            row.code,
                        ),
                        done: t('flats.deleted'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="listing?.reload()" />
</template>
