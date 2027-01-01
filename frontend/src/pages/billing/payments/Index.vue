<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import BillingIntro from '../BillingIntro.vue';
import {
    type Payment,
    paymentsUrl,
    usePaymentForm,
    usePaymentMethods,
} from './payments';

// The money received in a building, newest first (billing.view). Who records
// it (meta.manages) goes on to the receipt.
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const router = useRouter();
const title = computed(() => t('navigation.payments'));
const { record, today } = usePricedBuilding(props.building, title);
const { methodName } = usePaymentMethods();
const manages = ref(false);
const source = serverTableSource(
    paymentsUrl(props.building),
    (item) => item as Payment,
    (meta) => (manages.value = meta.manages === true),
);
const receipt = (payment: Payment) => ({
    name: 'building-payment',
    params: { building: props.building, payment: payment.id },
});
const { form } = usePaymentForm({
    building: props.building,
    today,
    received: (payment) => void router.push(receipt(payment)),
});
const columns = computed<TableColumn<Payment>[]>(() => [
    {
        key: 'payment_no',
        label: t('payment.number'),
        value: (row) => row.payment_no,
        sortable: true,
    },
    {
        key: 'customer',
        label: t('module.customer'),
        value: (row) => row.customer.name ?? '',
    },
    {
        key: 'received_at',
        label: t('payment.day'),
        value: (row) => row.received_at ?? '',
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'method',
        label: t('payment.method'),
        value: (row) => methodName(row.method),
    },
    {
        key: 'amount',
        label: t('dashboard.amount'),
        value: (row) => Number(row.amount),
        type: 'money',
        sortable: true,
    },
    {
        key: 'unallocated',
        label: t('payment.advance'),
        value: (row) => Number(row.unallocated),
        type: 'money',
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'payments',
        sortable: true,
    },
]);
</script>

<template>
    <ModuleListing
        export-filename="payments.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :row-link="receipt"
        :create-record="manages ? form : undefined"
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="payments"
            />
        </template>
    </ModuleListing>
</template>
