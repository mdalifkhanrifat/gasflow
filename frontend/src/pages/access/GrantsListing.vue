<script setup lang="ts">
import { Ban } from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { serverTableSource } from '@/lib/tableQuery';
import AccessViews from './AccessViews.vue';

interface Grant {
    id: number;
    direction: 'given' | 'received';
    building: { id: string; name: string } | null;
    partner: { id: string | null; name: string | null };
    access_role: string;
    valid_from: string;
    valid_to: string | null;
    status: string;
}

// The access grants of the organization: given (its buildings, to another
// organization named by its ID) or received. Only the owner revokes, and a
// revoked grant stays as history; a new grant is a new row.
const accessRoles = [
    'gas_vendor',
    'building_manager',
    'meter_reader',
    'auditor',
    'read_only',
] as const;
const { t } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const listing = useTemplateRef('listing');
const confirm = useTemplateRef('confirm');
const ownBuildings = ref<{ id: string; name: string }[]>([]);

watchEffect(() => {
    document.title = t('navigation.access') + ' - GasFlow';
});

onMounted(async () => {
    if (!can('building_access.grant')) {
        return;
    }
    const payload = (await readJson('/api/v1/tenancy/buildings')) as {
        data: { id: string; name: string; owned: boolean }[];
    };
    ownBuildings.value = payload.data.filter((building) => building.owned);
});

function roleName(code: string): string {
    return (accessRoles as readonly string[]).includes(code)
        ? t(`access.role.${code as (typeof accessRoles)[number]}`)
        : code;
}

const source = serverTableSource(
    '/api/v1/tenancy/access-grants',
    (item) => item as Grant,
);

const columns = computed<TableColumn<Grant>[]>(() => [
    {
        key: 'partner',
        label: t('access.partner'),
        value: (row) => row.partner.name ?? '',
        sortable: true,
    },
    {
        key: 'direction',
        label: t('access.direction'),
        value: (row) => t(`access.${row.direction}`),
    },
    {
        key: 'building',
        label: t('access.building'),
        value: (row) => row.building?.name ?? '',
        sortable: true,
    },
    {
        key: 'access_role',
        label: t('access.access_role'),
        value: (row) => roleName(row.access_role),
    },
    {
        key: 'valid_from',
        label: t('access.valid_from'),
        value: (row) => row.valid_from,
        type: 'date',
        sortable: true,
    },
    {
        key: 'valid_to',
        label: t('access.valid_to'),
        value: (row) => row.valid_to ?? '',
        type: 'date',
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'building_access_grants',
    },
]);

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    can('building_access.grant') && ownBuildings.value.length
        ? {
              label: t('access.grant'),
              description: t('access.grant_description'),
              layout: 'sheet',
              fields: [
                  {
                      name: 'building',
                      label: t('access.building'),
                      defaultValue: ownBuildings.value[0]?.id,
                      options: ownBuildings.value.map((building) => ({
                          value: building.id,
                          label: building.name,
                      })),
                  },
                  {
                      name: 'grantee',
                      label: t('access.grantee'),
                      hint: t('access.grantee_hint'),
                  },
                  {
                      name: 'access_role',
                      label: t('access.access_role'),
                      defaultValue: 'gas_vendor',
                      options: accessRoles.map((code) => ({
                          value: code,
                          label: roleName(code),
                      })),
                  },
                  {
                      name: 'valid_from',
                      label: t('access.valid_from'),
                      type: 'date',
                      defaultValue: new Date().toLocaleDateString('sv'),
                  },
                  {
                      name: 'valid_to',
                      label: t('access.valid_to'),
                      type: 'date',
                      optional: true,
                  },
              ],
              save: async (values) => {
                  await writeJson(
                      '/api/v1/tenancy/access-grants',
                      values,
                      'POST',
                  );
              },
          }
        : undefined,
);

function revocable(row: Grant): boolean {
    return (
        row.direction === 'given' &&
        ['pending', 'active'].includes(row.status) &&
        can('building_access.revoke')
    );
}

async function revoke(row: Grant): Promise<void> {
    const confirmed = await confirm.value?.ask({
        title: t('access.revoke_title'),
        message: t('access.revoke_message')
            .replace('{name}', row.partner.name ?? '')
            .replace('{building}', row.building?.name ?? ''),
        confirm: t('access.revoke'),
        danger: true,
    });
    if (!confirmed) {
        return;
    }
    try {
        await writeJson(`/api/v1/tenancy/access-grants/${row.id}`, {
            status: 'revoked',
        });
        notify(t('module.saved'));
        await listing.value?.reload();
    } catch {
        notify(t('module.save_failed'), 'danger');
    }
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="access-grants.csv"
        :title="t('navigation.access')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-label="(row) => row.partner.name ?? ''"
        :create-record="createRecord"
    >
        <template #intro>
            <AccessViews current="grants" />
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="revocable(row)"
                type="button"
                class="table-action hover:text-danger"
                :title="t('access.revoke')"
                :aria-label="t('access.revoke') + ': ' + row.partner.name"
                @click="revoke(row)"
            >
                <Ban />
            </button>
        </template>
    </ModuleListing>
    <ConfirmDialog ref="confirm" title-id="grant-confirm-title" />
</template>
