<script setup lang="ts">
import {
    ArrowRightLeft,
    Building,
    Building2,
    CircleCheck,
    Users,
} from '@lucide/vue';
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';
import { formatNumber } from '@/lib/format';
import {
    readTablePage,
    type TableSource,
    toSearchParams,
} from '@/lib/tableQuery';
import DirectoryBuildingsSheet from './DirectoryBuildingsSheet.vue';
import {
    type DirectoryOrganization,
    type DirectorySummary,
    readDirectorySummary,
} from './directory';
import OrganizationViews from './OrganizationViews.vue';
import type { OrganizationType } from './organizationTypes';

// Every organization on the platform (platform.organization_directory,
// D73-4): read-only figures through a narrow lookup, never a tenant's
// records. A row opens its buildings and subscriptions; staff with
// platform.organization_switch work inside one from there (reading and giving roles).
const { t, locale } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const { statusLabel } = useStatusCatalogue();
const { organization: current, switchInto } = useWorkspace();
const sheet = useTemplateRef('sheet');
const summary = ref<DirectorySummary | null>(null);

watchEffect(() => {
    document.title = t('organizations.directory_view') + ' - GasFlow';
});

// One request gives the page and the summary of the whole directory.
const source: TableSource<DirectoryOrganization> = {
    load: async (query) => {
        const payload = await readJson(
            `/api/v1/platform/organizations?${toSearchParams(query).toString()}`,
        );
        summary.value = readDirectorySummary(payload);
        return readTablePage(payload, (item) => item as DirectoryOrganization);
    },
};

const tiles = computed(() => {
    const value = summary.value;
    const count = (n: number | undefined) =>
        value ? formatNumber(n ?? 0, locale.value) : '–';
    const others = value
        ? Object.entries(value.statuses)
              .filter(([code]) => code !== 'active')
              .map(
                  ([code, n]) =>
                      `${statusLabel('organizations', code)}: ${formatNumber(n, locale.value)}`,
              )
              .join(' · ')
        : '';
    return [
        {
            label: t('organizations.total'),
            value: count(value?.organizations),
            icon: Building2,
        },
        {
            label: statusLabel('organizations', 'active'),
            value: count(value?.statuses.active),
            note: others || undefined,
            icon: CircleCheck,
        },
        {
            label: t('organizations.working_members'),
            value: count(value?.members),
            icon: Users,
        },
        {
            label: t('organizations.owned_buildings'),
            value: count(value?.buildings),
            icon: Building,
        },
    ];
});

const columns = computed<TableColumn<DirectoryOrganization>[]>(() => [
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
        key: 'member_count',
        label: t('organizations.members'),
        value: (row) => row.member_count,
        type: 'number',
        sortable: true,
    },
    {
        key: 'building_count',
        label: t('organizations.buildings'),
        value: (row) => row.building_count,
        type: 'number',
        sortable: true,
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

function canSwitch(row: DirectoryOrganization): boolean {
    return row.id !== current.value?.id && can('platform.organization_switch');
}

function showBuildings(row: DirectoryOrganization): void {
    sheet.value?.open(row);
}

async function workIn(row: DirectoryOrganization): Promise<void> {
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
        export-filename="organization-directory.csv"
        :title="t('organizations.directory_view')"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :row-label="(row) => row.name"
    >
        <template #intro>
            <OrganizationViews current="directory" />
            <p class="text-sm text-ink-muted">
                {{ t('organizations.directory_intro') }}
            </p>
            <dl class="grid grid-cols-2 gap-3.5 xl:grid-cols-4">
                <StatCard
                    v-for="tile in tiles"
                    :key="tile.label"
                    :label="tile.label"
                    :value="tile.value"
                    :note="tile.note"
                    :icon="tile.icon"
                />
            </dl>
        </template>
        <template #row-actions="{ row }">
            <button
                type="button"
                class="table-action"
                :title="t('organizations.show_buildings')"
                :aria-label="
                    t('organizations.show_buildings') + ': ' + row.name
                "
                @click="showBuildings(row)"
            >
                <Building2 />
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
    <DirectoryBuildingsSheet
        ref="sheet"
        :can-switch="canSwitch"
        @switch="workIn"
    />
</template>
