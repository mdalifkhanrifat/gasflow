<script setup lang="ts">
import { computed } from 'vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import type { Dispute } from '../billing';
import BillingIntro from '../BillingIntro.vue';
import { disputeCategories, disputesUrl } from '../corrections';

// The disputes about a building's bills, newest first (billing.view). Each
// opens its bill, where it is written down and answered.
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const title = computed(() => t('navigation.objections'));
const { record } = usePricedBuilding(props.building, title);
const source = serverTableSource(
    disputesUrl(props.building),
    (item) => item as Required<Dispute>,
);
const columns = computed<TableColumn<Required<Dispute>>[]>(() => [
    {
        key: 'dispute_no',
        label: t('dispute.number'),
        value: (row) => row.dispute_no,
    },
    {
        key: 'flat',
        label: t('module.flat'),
        value: (row) => row.invoice.flat ?? '',
    },
    {
        key: 'customer',
        label: t('module.customer'),
        value: (row) => row.invoice.customer,
    },
    {
        key: 'category',
        label: t('dispute.category'),
        value: (row) => t(`dispute.category.${row.category}`),
    },
    {
        key: 'created_at',
        label: t('correction.day'),
        value: (row) => row.created_at,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'billing_disputes',
        sortable: true,
    },
]);
const filters = computed(() => [
    {
        key: 'category',
        label: t('dispute.all_categories'),
        options: disputeCategories.map((value) => ({
            value,
            label: t(`dispute.category.${value}`),
        })),
    },
]);
</script>

<template>
    <ModuleListing
        export-filename="disputes.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :filters="filters"
        :row-key="(row) => String(row.id)"
        :row-link="
            (row) => ({
                name: 'building-invoice',
                params: { building, invoice: row.invoice.id },
            })
        "
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="objections"
            />
            <p class="text-sm text-ink-muted">{{ t('dispute.list_intro') }}</p>
        </template>
    </ModuleListing>
</template>
