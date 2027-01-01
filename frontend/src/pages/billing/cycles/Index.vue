<script setup lang="ts">
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { periodName } from '../../readings/readings';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { type BillingCycle, cyclesUrl } from '../billing';
import BillingIntro from '../BillingIntro.vue';

// The months a building was billed for, newest first (billing.view).
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const title = computed(() => t('navigation.cycles'));
const { record } = usePricedBuilding(props.building, title);
const manages = ref(false);

const source = serverTableSource(
    cyclesUrl(props.building),
    (item) => item as BillingCycle,
    (meta) => {
        manages.value = meta.manages === true;
    },
);

const columns = computed<TableColumn<BillingCycle>[]>(() => [
    {
        key: 'starts_on',
        label: t('module.period'),
        value: (row) => periodName(row, locale.value),
        sortable: true,
    },
    {
        key: 'vendor',
        label: t('ownership.vendor'),
        value: (row) => row.vendor ?? '',
    },
    {
        key: 'invoices',
        label: t('cycle.bills'),
        value: (row) => row.invoices,
        type: 'number',
    },
    {
        key: 'total',
        label: t('invoice.total'),
        value: (row) => Number(row.total),
        type: 'money',
    },
    {
        key: 'due_on',
        label: t('dashboard.due'),
        value: (row) => row.due_on,
        type: 'date',
        includeYear: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'billing_cycles',
        sortable: true,
    },
]);
</script>

<template>
    <ModuleListing
        export-filename="billing-cycles.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-link="
            (row) => ({
                name: 'building-billing-cycle',
                params: { building, cycle: row.id },
            })
        "
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="cycles"
            />
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-ink-muted">{{ t('cycle.intro') }}</p>
                <RouterLink
                    v-if="manages"
                    :to="{ name: 'building-bill-month', params: { building } }"
                    class="ui-button ui-button-primary"
                >
                    <Plus />
                    {{ t('cycle.start') }}
                </RouterLink>
            </div>
        </template>
    </ModuleListing>
</template>
