<script setup lang="ts">
import { RotateCcw } from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import ReasonDialog from '@/components/app/forms/ReasonDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import { serverTableSource, type TableSource } from '@/lib/tableQuery';

interface HiddenTable {
    entity: string;
    module: string;
    hidden: number;
}

interface HiddenRecord {
    entity: string;
    record_key: string;
    title: string | null;
    deleted_at: string;
    deleted_by: string | null;
    reason: string | null;
    // Only with audit.view.
    device_kind?: string | null;
    ip_city?: string | null;
    ip_country?: string | null;
}

// The recycle bin (D78): the tables that hold hidden rows the user may see,
// the rows of the chosen one (?table=), and restoring one with a reason.
const { t, locale } = useLocale();
const { can } = useCan();
const route = useRoute();
const router = useRouter();
const listing = useTemplateRef('listing');
const restoreDialog = useTemplateRef('restoreDialog');
const tables = ref<HiddenTable[]>();
const failed = ref(false);

watchEffect(() => {
    document.title = t('navigation.recycle_bin') + ' - GasFlow';
});

async function loadTables(): Promise<void> {
    try {
        const payload = (await readJson('/api/v1/recycle-bin')) as {
            data: HiddenTable[];
        };
        tables.value = payload.data;
        failed.value = false;
    } catch {
        failed.value = true;
    }
}
onMounted(() => void loadTables());

const entity = computed(() => {
    const requested = route.query.table;
    const listed = tables.value ?? [];
    return (
        listed.find((table) => table.entity === requested)?.entity ??
        listed[0]?.entity ??
        ''
    );
});

function choose(next: string): void {
    void router.replace({ query: { ...route.query, table: next } });
}

function tableName(name: string): string {
    return (
        t(`recycle_bin.entity.${name}` as Parameters<typeof t>[0]) ||
        name.replaceAll('_', ' ')
    );
}

// The chosen table's rows; none until the tables are known.
const source: TableSource<HiddenRecord> & { changes: () => string } = {
    load: (query) =>
        entity.value
            ? serverTableSource(
                  `/api/v1/recycle-bin/${entity.value}`,
                  (item) => item as HiddenRecord,
              ).load(query)
            : Promise.resolve({ rows: [], total: 0, page: 1, lastPage: 1 }),
    changes: () => entity.value,
};

function place(row: HiddenRecord): string {
    return [row.ip_city, row.ip_country].filter(Boolean).join(', ');
}

const columns = computed<TableColumn<HiddenRecord>[]>(() => [
    {
        key: 'title',
        label: t('recycle_bin.record'),
        value: (row) => row.title ?? row.record_key,
    },
    {
        key: 'deleted_by',
        label: t('recycle_bin.deleted_by'),
        value: (row) => row.deleted_by ?? '',
    },
    {
        key: 'deleted_at',
        label: t('recycle_bin.deleted_at'),
        value: (row) => row.deleted_at,
        type: 'date',
    },
    {
        key: 'reason',
        label: t('recycle_bin.reason'),
        value: (row) => row.reason ?? '',
    },
    ...(can('audit.view')
        ? [{ key: 'place', label: t('active_users.place'), value: place }]
        : []),
]);

function restore(row: HiddenRecord): void {
    restoreDialog.value?.open({
        title: t('recycle_bin.restore'),
        subject: `${tableName(row.entity)} · ${row.title ?? row.record_key}`,
        confirm: t('recycle_bin.restore'),
        done: t('recycle_bin.restored'),
        url: `/api/v1/recycle-bin/${row.entity}/${encodeURIComponent(row.record_key)}/restore`,
    });
}

async function restored(): Promise<void> {
    await loadTables();
    await listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="recycle-bin.csv"
        :title="t('navigation.recycle_bin')"
        :columns="columns"
        :source="source"
        :row-key="(row) => `${row.entity}:${row.record_key}`"
        :row-label="(row) => row.title ?? row.record_key"
    >
        <template #intro>
            <p class="text-sm text-ink-muted">{{ t('recycle_bin.intro') }}</p>
            <StatePanel
                v-if="failed"
                state="error"
                :title="t('module.load_failed')"
            />
            <StatePanel
                v-else-if="tables && !tables.length"
                state="empty"
                :title="t('recycle_bin.empty')"
                :description="t('recycle_bin.empty_detail')"
            />
            <nav
                v-else-if="tables"
                :aria-label="t('recycle_bin.tables')"
                class="flex flex-wrap gap-2"
            >
                <button
                    v-for="table in tables"
                    :key="table.entity"
                    type="button"
                    class="ui-button"
                    :class="{ 'ui-button-primary': table.entity === entity }"
                    :aria-current="table.entity === entity || undefined"
                    @click="choose(table.entity)"
                >
                    {{ tableName(table.entity) }}
                    <span class="tabular-nums">{{
                        formatNumber(table.hidden, locale)
                    }}</span>
                </button>
            </nav>
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="can('recycle_bin.restore')"
                type="button"
                class="ui-button ui-control-compact whitespace-nowrap"
                @click="restore(row)"
            >
                <RotateCcw />
                {{ t('recycle_bin.restore') }}
            </button>
        </template>
    </ModuleListing>
    <ReasonDialog ref="restoreDialog" @done="restored" />
</template>
