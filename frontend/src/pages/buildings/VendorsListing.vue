<script setup lang="ts">
import { CircleCheck } from '@lucide/vue';
import { computed, ref, useTemplateRef, watch, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { buildingsUrl, type VendorAssignment } from './buildings';
import OwnershipViews from './OwnershipViews.vue';

// The gas vendors of a building over time. A new assignment ends the active
// one the day before; an active one is ended (with valid_to) or cancelled
// (the API refuses once tariffs, receipts or invoices use it).
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const { statusOptions } = useStatusCatalogue();
const changes = useTemplateRef('changes');
const name = ref('');
const manages = ref(false);
const vendors = ref<{ public_id: string; name: string }[]>([]);
const url = `${buildingsUrl}/${props.building}/vendor-assignments`;

watchEffect(() => {
    document.title =
        [t('ownership.vendors_view'), name.value].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

const columns = computed<TableColumn<VendorAssignment>[]>(() => [
    {
        key: 'vendor',
        label: t('ownership.vendor'),
        value: (row) => row.vendor.name,
        sortable: true,
    },
    {
        key: 'agreement_reference',
        label: t('ownership.agreement'),
        value: (row) => row.agreement_reference ?? '',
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
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'building_vendor_assignments',
        sortable: true,
    },
]);

const source = useWholeListSource<VendorAssignment>(
    url,
    () => columns.value,
    (meta) => {
        manages.value = meta.manages === true;
    },
);

// The vendors to choose from, read only for someone who assigns one.
watch(manages, async (value) => {
    if (!value || vendors.value.length) {
        return;
    }
    const payload = (await readJson('/api/v1/gas-vendors')) as {
        data: { public_id: string; name: string }[];
    };
    vendors.value = payload.data;
});

const today = (): string => new Date().toLocaleDateString('sv');

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    manages.value && vendors.value.length
        ? {
              label: t('ownership.assign_vendor'),
              description: name.value,
              layout: 'sheet',
              fields: [
                  {
                      name: 'vendor',
                      label: t('ownership.vendor'),
                      defaultValue: vendors.value[0]?.public_id,
                      options: vendors.value.map((vendor) => ({
                          value: vendor.public_id,
                          label: vendor.name,
                      })),
                  },
                  {
                      name: 'agreement_reference',
                      label: t('ownership.agreement'),
                      optional: true,
                  },
                  {
                      name: 'valid_from',
                      label: t('ownership.valid_from'),
                      hint: t('ownership.assign_hint'),
                      type: 'date',
                      defaultValue: today(),
                  },
              ],
              save: async (values) => {
                  await writeJson(url, values, 'POST');
                  await source.refresh();
              },
          }
        : undefined,
);

function close(row: VendorAssignment): void {
    changes.value?.edit({
        url: `${url}/${row.id}/status`,
        label: t('module.change_status'),
        record: row.vendor.name,
        fields: [
            {
                name: 'status',
                label: t('module.new_status'),
                defaultValue: 'ended',
                options: statusOptions('building_vendor_assignments')
                    .filter(({ code }) => code !== 'active')
                    .map(({ code, label }) => ({ value: code, label })),
            },
            {
                name: 'valid_to',
                label: t('ownership.valid_to'),
                hint: t('ownership.close_hint'),
                type: 'date',
                min: row.valid_from,
                defaultValue: today(),
                optional: true,
            },
        ],
    });
}
</script>

<template>
    <ModuleListing
        export-filename="gas-vendors.csv"
        :title="t('navigation.ownerships')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
    >
        <template #intro>
            <OwnershipViews
                :building="props.building"
                current="vendors"
                @loaded="name = $event"
            />
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="manages && row.status === 'active'"
                type="button"
                class="table-action"
                :title="t('module.change_status')"
                :aria-label="t('module.change_status') + ': ' + row.vendor.name"
                @click="close(row)"
            >
                <CircleCheck />
            </button>
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="source.refresh()" />
</template>
