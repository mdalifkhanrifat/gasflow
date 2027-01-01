<script setup lang="ts">
import { computed } from 'vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import type { CreditNote } from '../billing';
import BillingIntro from '../BillingIntro.vue';
import { creditNotesUrl } from '../corrections';

// The credit notes of a building, newest first (billing.view); the status
// filter finds those waiting for approval. Each opens its bill, where it is
// written and decided.
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const title = computed(() => t('navigation.credit_notes'));
const { record } = usePricedBuilding(props.building, title);
const source = serverTableSource(
    creditNotesUrl(props.building),
    (item) => item as Required<CreditNote>,
);
const columns = computed<TableColumn<Required<CreditNote>>[]>(() => [
    {
        key: 'credit_note_no',
        label: t('credit.number'),
        value: (row) => row.credit_note_no,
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
        key: 'amount',
        label: t('credit.amount'),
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
        statusEntity: 'credit_notes',
        sortable: true,
    },
]);
</script>

<template>
    <ModuleListing
        export-filename="credit-notes.csv"
        :title="title"
        :columns="columns"
        :source="source"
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
                current="credit_notes"
            />
            <p class="text-sm text-ink-muted">{{ t('credit.list_intro') }}</p>
        </template>
    </ModuleListing>
</template>
