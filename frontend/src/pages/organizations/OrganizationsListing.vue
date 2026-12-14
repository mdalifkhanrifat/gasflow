<script setup lang="ts">
import { ArrowRightLeft, Pencil } from '@lucide/vue';
import { computed, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { loadCurrentUser } from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';
import { serverTableSource } from '@/lib/tableQuery';
import OrganizationProfileDialog, {
    type OrganizationProfile,
} from './OrganizationProfileDialog.vue';
import OrganizationViews from './OrganizationViews.vue';
import { type OrganizationType, organizationTypes } from './organizationTypes';

// Organizations (D64-2): the platform super admin's own organizations or
// those the user works in. The super admin creates one with its first
// admin's invitation; an admin edits their organization's profile; staff
// with the switch permission work inside one (reading and giving roles).
const { t } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const { organization: current, switchInto } = useWorkspace();
const listing = useTemplateRef('listing');
const profileDialog = useTemplateRef('profileDialog');

watchEffect(() => {
    document.title = t('navigation.organizations') + ' - GasFlow';
});

function toProfile(item: unknown): OrganizationProfile {
    return item as OrganizationProfile;
}

const source = serverTableSource('/api/v1/organizations', toProfile);

const columns = computed<TableColumn<OrganizationProfile>[]>(() => [
    {
        key: 'name',
        label: t('module.organization'),
        value: (row) => row.name,
        sortable: true,
    },
    {
        key: 'code',
        label: t('organizations.code'),
        value: (row) => row.code,
        sortable: true,
    },
    {
        key: 'organization_type',
        label: t('module.type'),
        value: (row) =>
            t(
                `organizations.type.${row.organization_type as OrganizationType}`,
            ),
    },
    {
        key: 'email',
        label: t('organizations.email'),
        value: (row) => row.email ?? '',
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'organizations',
    },
    {
        key: 'created_at',
        label: t('organizations.created'),
        value: (row) => row.created_at,
        type: 'date',
        sortable: true,
    },
]);

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    can('organization.create')
        ? {
              label: t('organizations.create'),
              description: t('organizations.create_description'),
              layout: 'sheet',
              fields: [
                  { name: 'name', label: t('module.organization') },
                  {
                      name: 'code',
                      label: t('organizations.code'),
                      hint: t('organizations.code_hint'),
                  },
                  {
                      name: 'organization_type',
                      label: t('module.type'),
                      defaultValue: 'gas_vendor',
                      options: organizationTypes.map((type) => ({
                          value: type,
                          label: t(`organizations.type.${type}`),
                      })),
                  },
                  {
                      name: 'email',
                      label: t('organizations.email'),
                      type: 'email',
                      optional: true,
                  },
                  {
                      name: 'phone',
                      label: t('organizations.phone'),
                      optional: true,
                  },
                  {
                      name: 'admin_email',
                      label: t('organizations.admin_email'),
                      type: 'email',
                      hint: t('organizations.admin_hint'),
                  },
                  {
                      name: 'admin_name',
                      label: t('organizations.admin_name'),
                      optional: true,
                  },
              ],
              save: async (values) => {
                  await writeJson('/api/v1/organizations', values, 'POST');
              },
          }
        : undefined,
);

function canEdit(row: OrganizationProfile): boolean {
    return row.id === current.value?.id && can('organization.update');
}

function canSwitch(row: OrganizationProfile): boolean {
    return row.id !== current.value?.id && can('platform.organization_switch');
}

function edit(row: OrganizationProfile): void {
    void profileDialog.value?.open(row);
}

async function saved(): Promise<void> {
    notify(t('module.saved'));
    await loadCurrentUser();
    await listing.value?.reload();
}

async function workIn(row: OrganizationProfile): Promise<void> {
    try {
        await switchInto(row.id);
        notify(t('organizations.switched').replace('{organization}', row.name));
    } catch {
        notify(t('workspace.change_failed'), 'danger');
    }
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="organizations.csv"
        :title="t('navigation.organizations')"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :create-record="createRecord"
    >
        <template #intro>
            <OrganizationViews current="own" />
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="canEdit(row)"
                type="button"
                class="table-action"
                :title="t('organizations.edit_profile')"
                :aria-label="t('organizations.edit_profile') + ': ' + row.name"
                @click="edit(row)"
            >
                <Pencil />
            </button>
            <button
                v-if="canSwitch(row)"
                type="button"
                class="table-action"
                :title="t('organizations.switch_into')"
                :aria-label="t('organizations.switch_into') + ': ' + row.name"
                @click="workIn(row)"
            >
                <ArrowRightLeft />
            </button>
        </template>
    </ModuleListing>
    <OrganizationProfileDialog ref="profileDialog" @saved="saved" />
</template>
