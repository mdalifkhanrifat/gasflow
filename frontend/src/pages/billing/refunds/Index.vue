<script setup lang="ts">
import { computed } from 'vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import BillingIntro from '../BillingIntro.vue';
import { type Refund, refundsUrl } from '../payments/payments';

// The refunds of a building, newest first (billing.view); the status filter
// finds those waiting. Each opens its receipt, where it is decided.
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const title = computed(() => t('navigation.refunds'));
const { record } = usePricedBuilding(props.building, title);
const source = serverTableSource(
    refundsUrl(props.building),
    (item) => item as Required<Refund>,
);
const columns = computed<TableColumn<Required<Refund>>[]>(() => [
    {
        key: 'refund_no',
        label: t('refund.number'),
        value: (row) => row.refund_no,
    },
    {
        key: 'customer',
        label: t('module.customer'),
        value: (row) => row.payment.customer ?? '',
    },
    {
        key: 'amount',
        label: t('dashboard.amount'),
        value: (row) => Number(row.amount),
        type: 'money',
        sortable: true,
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
        statusEntity: 'refunds',
        sortable: true,
    },
]);
</script>

<template>
    <ModuleListing
        export-filename="refunds.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-link="
            (row) => ({
                name: 'building-payment',
                params: { building, payment: row.payment.id },
            })
        "
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="refunds"
            />
            <p class="text-sm text-ink-muted">{{ t('refund.list_intro') }}</p>
        </template>
    </ModuleListing>
</template>
