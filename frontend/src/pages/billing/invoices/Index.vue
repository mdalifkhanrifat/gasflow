<script setup lang="ts">
import { computed } from 'vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { type Invoice, invoicesUrl } from '../billing';
import BillingIntro from '../BillingIntro.vue';
import { invoiceColumns } from './columns';

// Every bill of a building, the newest month first (billing.view).
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const title = computed(() => t('navigation.invoices'));
const { record } = usePricedBuilding(props.building, title);
const source = serverTableSource(
    invoicesUrl(props.building),
    (item) => item as Invoice,
);
const columns = computed<TableColumn<Invoice>[]>(() => {
    const [number, ...others] = invoiceColumns(t);
    return [
        number,
        {
            key: 'ends_on',
            label: t('module.period'),
            value: (row) => row.ends_on.slice(0, 7),
            type: 'month',
        },
        ...others,
    ];
});
</script>

<template>
    <ModuleListing
        export-filename="invoices.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :row-link="
            (row) => ({
                name: 'building-invoice',
                params: { building, invoice: row.id },
            })
        "
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="invoices"
            />
        </template>
    </ModuleListing>
</template>
