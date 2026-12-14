<script setup lang="ts">
import { CircleCheck, Pencil, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watchEffect } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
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
const { can } = useCan();
const { notify } = useToast();
const { statusOptions } = useStatusCatalogue();
const { reloadBuildings } = useWorkspace();
const listing = useTemplateRef('listing');
const confirm = useTemplateRef('confirm');
const changeDialog = useTemplateRef('changeDialog');
const change = ref<RecordCreateDefinition>();
const busy = ref(false);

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

async function openChange(definition: RecordCreateDefinition): Promise<void> {
    change.value = definition;
    await nextTick();
    await changeDialog.value?.open();
}

function edit(row: Building): void {
    const fields = buildingFields(row);
    void openChange({
        label: t('buildings.edit'),
        description: row.name,
        layout: 'sheet',
        fields,
        save: async (values) => {
            // A field left empty is not among the values: it is cleared.
            await writeJson(`${buildingsUrl}/${row.id}`, {
                ...Object.fromEntries(fields.map(({ name }) => [name, null])),
                ...values,
            });
        },
    });
}

function changeStatus(row: Building): void {
    const options = statusOptions('buildings')
        .filter(
            ({ code }) => code !== row.status && movableStatuses.includes(code),
        )
        .map(({ code, label }) => ({ value: code, label }));
    void openChange({
        label: t('buildings.change_status'),
        description: row.name,
        fields: [
            {
                name: 'status',
                label: t('buildings.new_status'),
                hint: t('buildings.status_hint'),
                defaultValue: options[0]?.value,
                options,
            },
        ],
        save: async (values) => {
            await writeJson(`${buildingsUrl}/${row.id}/status`, values);
        },
    });
}

async function changed(message: string): Promise<void> {
    notify(message);
    await Promise.all([listing.value?.reload(), reloadBuildings()]);
}

async function remove(row: Building): Promise<void> {
    const confirmed = await confirm.value?.ask({
        title: t('buildings.delete_title'),
        message: t('buildings.delete_message').replace('{building}', row.name),
        confirm: t('module.delete'),
        danger: true,
    });
    if (!confirmed) {
        return;
    }
    busy.value = true;
    try {
        await writeJson(`${buildingsUrl}/${row.id}`, {}, 'DELETE');
        await changed(t('buildings.deleted'));
    } catch (error) {
        notify(
            (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed'),
            'danger',
        );
    } finally {
        busy.value = false;
    }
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
            <template v-if="canChange(row)">
                <button
                    type="button"
                    class="table-action"
                    :title="t('buildings.edit')"
                    :aria-label="t('buildings.edit') + ': ' + row.name"
                    @click="edit(row)"
                >
                    <Pencil />
                </button>
                <button
                    type="button"
                    class="table-action"
                    :title="t('buildings.change_status')"
                    :aria-label="t('buildings.change_status') + ': ' + row.name"
                    @click="changeStatus(row)"
                >
                    <CircleCheck />
                </button>
                <button
                    type="button"
                    class="table-action"
                    :title="t('buildings.delete')"
                    :aria-label="t('buildings.delete') + ': ' + row.name"
                    :disabled="busy"
                    @click="remove(row)"
                >
                    <Trash2 />
                </button>
            </template>
        </template>
    </ModuleListing>
    <RecordCreateDialog
        v-if="change"
        ref="changeDialog"
        title-id="building-change-title"
        :definition="change"
        @created="changed(t('module.saved'))"
    />
    <ConfirmDialog ref="confirm" title-id="building-confirm-title" />
</template>
