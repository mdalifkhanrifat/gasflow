<script setup lang="ts">
import { DoorOpen, Gauge, ListChecks, ScrollText } from '@lucide/vue';
import { computed, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useWorkspace } from '@/composables/useWorkspace';
import { serverTableSource } from '@/lib/tableQuery';
import {
    billingModes,
    type Building,
    buildingsUrl,
    movableStatuses,
} from './buildings';

// Buildings (D80-6B): the organization's own and granted ones
// (building.view). The owner's holder of building.create adds one, of
// building.update changes, moves and deletes it; a grantee only reads.
const { t } = useLocale();
const { can, canOpen } = useCan();
const { reloadBuildings } = useWorkspace();
const listing = useTemplateRef('listing');
const changes = useTemplateRef('changes');

watchEffect(() => {
    document.title = t('buildings.title') + ' - GasFlow';
});

const source = serverTableSource(buildingsUrl, (item) => item as Building);

const columns = computed<TableColumn<Building>[]>(() => [
    {
        key: 'name',
        label: t('buildings.name'),
        value: (row) => row.name,
        sortable: true,
    },
    {
        key: 'code',
        label: t('buildings.code'),
        value: (row) => row.code,
        sortable: true,
    },
    {
        key: 'city',
        label: t('buildings.city'),
        value: (row) => row.city ?? '',
        sortable: true,
    },
    {
        key: 'billing_mode',
        label: t('buildings.billing_mode'),
        value: (row) => t(`buildings.mode.${row.billing_mode}`),
    },
    {
        key: 'owned',
        label: t('buildings.access'),
        value: (row) => t(row.owned ? 'buildings.owned' : 'buildings.granted'),
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'buildings',
        sortable: true,
    },
]);

// What the record dialog shows besides the columns.
function moreDetails(row: Building): { label: string; value: string }[] {
    return [
        { label: t('buildings.address'), value: row.address },
        { label: t('buildings.district'), value: row.district },
        {
            label: t('buildings.gas_account'),
            value: row.utility_account_reference,
        },
    ].flatMap(({ label, value }) => (value ? [{ label, value }] : []));
}

// The form of a new building, or of the given one.
function buildingFields(row?: Building): RecordCreateDefinition['fields'] {
    return [
        {
            name: 'name',
            label: t('buildings.name'),
            defaultValue: row?.name,
        },
        {
            name: 'code',
            label: t('buildings.code'),
            hint: t('buildings.code_hint'),
            defaultValue: row?.code,
        },
        {
            name: 'address',
            label: t('buildings.address'),
            defaultValue: row?.address ?? '',
            optional: true,
        },
        {
            name: 'city',
            label: t('buildings.city'),
            defaultValue: row?.city ?? '',
            optional: true,
        },
        {
            name: 'district',
            label: t('buildings.district'),
            defaultValue: row?.district ?? '',
            optional: true,
        },
        {
            name: 'billing_mode',
            label: t('buildings.billing_mode'),
            defaultValue: row?.billing_mode ?? billingModes[0],
            options: billingModes.map((mode) => ({
                value: mode,
                label: t(`buildings.mode.${mode}`),
            })),
        },
        {
            name: 'utility_account_reference',
            label: t('buildings.gas_account'),
            defaultValue: row?.utility_account_reference ?? '',
            optional: true,
        },
    ];
}

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    can('building.create')
        ? {
              label: t('buildings.add'),
              description: t('buildings.add_description'),
              layout: 'sheet',
              fields: buildingFields(),
              save: async (values) => {
                  await writeJson(buildingsUrl, values, 'POST');
                  void reloadBuildings();
              },
          }
        : undefined,
);

function canChange(row: Building): boolean {
    return row.owned && can('building.update');
}

async function changed(): Promise<void> {
    await Promise.all([listing.value?.reload(), reloadBuildings()]);
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="buildings.csv"
        :title="t('buildings.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :create-record="createRecord"
    >
        <template #intro>
            <p class="text-sm text-ink-muted">{{ t('buildings.intro') }}</p>
        </template>
        <template #record-details="{ row }">
            <dl
                v-if="moreDetails(row).length"
                class="mt-3 grid gap-3 sm:grid-cols-2"
            >
                <div v-for="detail in moreDetails(row)" :key="detail.label">
                    <dt class="text-field-label text-ink-muted">
                        {{ detail.label }}
                    </dt>
                    <dd class="text-field-output font-medium text-ink">
                        {{ detail.value }}
                    </dd>
                </div>
            </dl>
        </template>
        <template #row-actions="{ row }">
            <RouterLink
                :to="{ name: 'building-flats', params: { building: row.id } }"
                class="table-action"
                :title="t('flats.title')"
                :aria-label="t('flats.title') + ': ' + row.name"
            >
                <DoorOpen />
            </RouterLink>
            <RouterLink
                v-if="can('meter.view')"
                :to="{ name: 'building-meters', params: { building: row.id } }"
                class="table-action"
                :title="t('navigation.meters')"
                :aria-label="t('navigation.meters') + ': ' + row.name"
            >
                <Gauge />
            </RouterLink>
            <RouterLink
                v-if="can('ownership.view')"
                :to="{
                    name: 'building-ownership',
                    params: { building: row.id },
                }"
                class="table-action"
                :title="t('navigation.ownerships')"
                :aria-label="t('navigation.ownerships') + ': ' + row.name"
            >
                <ScrollText />
            </RouterLink>
            <RouterLink
                v-if="
                    canOpen({
                        permission: 'setup.view',
                        feature: 'module.system_setup',
                    })
                "
                :to="{ name: 'building-setup', params: { building: row.id } }"
                class="table-action"
                :title="t('navigation.setup')"
                :aria-label="t('navigation.setup') + ': ' + row.name"
            >
                <ListChecks />
            </RouterLink>
            <RecordChangeButtons
                v-if="canChange(row)"
                :record="row.name"
                @edit="
                    changes?.edit({
                        url: `${buildingsUrl}/${row.id}`,
                        label: t('buildings.edit'),
                        record: row.name,
                        fields: buildingFields(row),
                    })
                "
                @status="
                    changes?.changeStatus({
                        url: `${buildingsUrl}/${row.id}`,
                        record: row.name,
                        entity: 'buildings',
                        current: row.status,
                        codes: movableStatuses,
                        hint: t('buildings.status_hint'),
                    })
                "
                @remove="
                    changes?.remove({
                        url: `${buildingsUrl}/${row.id}`,
                        title: t('buildings.delete_title'),
                        message: t('buildings.delete_message').replace(
                            '{building}',
                            row.name,
                        ),
                        done: t('buildings.deleted'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="changed" />
</template>
