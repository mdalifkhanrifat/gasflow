<script setup lang="ts">
import { UserCog, UserMinus } from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import RolesDialog from '@/components/app/forms/RolesDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { roleLabel } from '@/lib/roles';
import { serverTableSource } from '@/lib/tableQuery';
import AccessViews from './AccessViews.vue';

interface Placement {
    id: number;
    status: string;
    valid_from: string;
    valid_to: string | null;
    building: { id: string; name: string };
    membership_id: number;
    user: { id: string; name: string; email: string };
    roles: string[];
}

// Where the organization's own people work: a member placed in one of its
// buildings (or a granted one) with building roles, which count only
// there. Ending keeps the row as history; placing the member again reuses it.
const { t } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const listing = useTemplateRef('listing');
const confirm = useTemplateRef('confirm');
const rolesDialog = useTemplateRef('rolesDialog');
const buildings = ref<{ id: string; name: string }[]>([]);
const members = ref<{ id: number; name: string }[]>([]);
const buildingRoles = ref<string[]>([]);

watchEffect(() => {
    document.title =
        t('access.people_view') + ' - ' + t('navigation.access') + ' - GasFlow';
});

onMounted(async () => {
    if (!can('building_membership.assign')) {
        return;
    }
    const [buildingList, memberList, roleList] = await Promise.all([
        readJson('/api/v1/tenancy/buildings') as Promise<{
            data: { id: string; name: string }[];
        }>,
        can('membership.view')
            ? (readJson(
                  '/api/v1/tenancy/memberships?filter[status]=active&per_page=100',
              ) as Promise<{ data: { id: number; user: { name: string } }[] }>)
            : Promise.resolve({ data: [] }),
        can('role.view')
            ? (readJson('/api/v1/roles?scope=building') as Promise<{
                  data: { code: string }[];
              }>)
            : Promise.resolve({ data: [] }),
    ]);
    buildings.value = buildingList.data;
    members.value = memberList.data.map((member) => ({
        id: member.id,
        name: member.user.name,
    }));
    buildingRoles.value = roleList.data.map((role) => role.code);
});

const source = serverTableSource(
    '/api/v1/tenancy/building-memberships',
    (item) => item as Placement,
);

const columns = computed<TableColumn<Placement>[]>(() => [
    {
        key: 'name',
        label: t('users.name'),
        value: (row) => row.user.name,
        sortable: true,
    },
    { key: 'email', label: t('users.email'), value: (row) => row.user.email },
    {
        key: 'building',
        label: t('access.building'),
        value: (row) => row.building.name,
        sortable: true,
    },
    {
        key: 'roles',
        label: t('users.roles'),
        value: (row) => row.roles.map((code) => roleLabel(t, code)).join(', '),
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'building_memberships',
    },
    {
        key: 'valid_from',
        label: t('access.since'),
        value: (row) => row.valid_from,
        type: 'date',
        sortable: true,
    },
]);

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    can('building_membership.assign') &&
    members.value.length &&
    buildings.value.length
        ? {
              label: t('access.place'),
              description: t('access.place_description'),
              fields: [
                  {
                      name: 'membership',
                      label: t('access.member'),
                      defaultValue: String(members.value[0]?.id ?? ''),
                      options: members.value.map((member) => ({
                          value: String(member.id),
                          label: member.name,
                      })),
                  },
                  {
                      name: 'building',
                      label: t('access.building'),
                      defaultValue: buildings.value[0]?.id,
                      options: buildings.value.map((building) => ({
                          value: building.id,
                          label: building.name,
                      })),
                  },
                  ...(buildingRoles.value.length
                      ? [
                            {
                                name: 'role',
                                label: t('users.role'),
                                defaultValue: buildingRoles.value[0],
                                options: buildingRoles.value.map((code) => ({
                                    value: code,
                                    label: roleLabel(t, code),
                                })),
                            },
                        ]
                      : []),
              ],
              save: async ({ role, membership, ...values }) => {
                  await writeJson(
                      '/api/v1/tenancy/building-memberships',
                      {
                          ...values,
                          membership: Number(membership),
                          roles: role ? [role] : [],
                      },
                      'POST',
                  );
              },
          }
        : undefined,
);

async function end(row: Placement): Promise<void> {
    const confirmed = await confirm.value?.ask({
        title: t('access.end_title'),
        message: t('access.end_message')
            .replace('{name}', row.user.name)
            .replace('{building}', row.building.name),
        confirm: t('access.end'),
        danger: true,
    });
    if (!confirmed) {
        return;
    }
    try {
        await writeJson(
            `/api/v1/tenancy/building-memberships/${row.id}`,
            {},
            'DELETE',
        );
        notify(t('module.saved'));
        await listing.value?.reload();
    } catch {
        notify(t('module.save_failed'), 'danger');
    }
}

async function rolesSaved(): Promise<void> {
    notify(t('module.saved'));
    await listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="building-members.csv"
        :title="t('navigation.access')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-label="(row) => row.user.name"
        :create-record="createRecord"
    >
        <template #intro>
            <AccessViews current="people" />
        </template>
        <template #row-actions="{ row }">
            <template
                v-if="
                    can('building_membership.assign') &&
                    row.status !== 'revoked'
                "
            >
                <button
                    v-if="buildingRoles.length"
                    type="button"
                    class="table-action"
                    :title="t('users.roles_title')"
                    :aria-label="t('users.roles_title') + ': ' + row.user.name"
                    @click="
                        rolesDialog?.open({
                            id: row.id,
                            name: row.user.name + ' · ' + row.building.name,
                            roles: row.roles,
                        })
                    "
                >
                    <UserCog />
                </button>
                <button
                    type="button"
                    class="table-action hover:text-danger"
                    :title="t('access.end')"
                    :aria-label="t('access.end') + ': ' + row.user.name"
                    @click="end(row)"
                >
                    <UserMinus />
                </button>
            </template>
        </template>
    </ModuleListing>
    <RolesDialog
        ref="rolesDialog"
        title-id="placement-roles-title"
        :roles="buildingRoles"
        :url="(id) => `/api/v1/tenancy/building-memberships/${id}`"
        @saved="rolesSaved"
    />
    <ConfirmDialog ref="confirm" title-id="placement-confirm-title" />
</template>
