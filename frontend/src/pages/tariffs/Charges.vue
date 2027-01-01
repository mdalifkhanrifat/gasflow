<script setup lang="ts">
import { computed } from 'vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import PriceList from './PriceList.vue';
import { chargeForm } from './tariffForms';
import { calculations, type Charge, type Fact } from './tariffs';

// What is added to a building's gas bills (tariff.view).
defineProps<{ building: string }>();
const { t, locale } = useLocale();

// "100 taka per bill", "0.5 taka per m³", "5% of the gas charge".
const amount = (row: Charge): string =>
    t(`tariffs.amount.${row.calculation_type}`).replace(
        '{amount}',
        formatNumber(Number(row.amount), locale.value, 4),
    );

const columns = computed<TableColumn<Charge>[]>(() => [
    {
        key: 'charge_code',
        label: t('tariffs.charges.code'),
        value: (row) => row.charge_code,
        sortable: true,
    },
    { key: 'amount', label: t('tariffs.charges.amount'), value: amount },
]);

const filters = computed(() => [
    {
        key: 'calculation_type',
        label: t('tariffs.charges.any_calculation'),
        options: calculations.map((value) => ({
            value,
            label: t(`tariffs.calculation.${value}`),
        })),
    },
]);

const facts = (row: Charge): Fact[] => [
    { label: t('tariffs.charges.amount'), value: amount(row) },
    { label: t('tariffs.charges.code'), value: row.charge_code },
];
</script>

<template>
    <PriceList
        :building="building"
        kind="charges"
        entity="building_charge_rules"
        approved="active"
        :columns="columns"
        :facts="facts"
        :filters="filters"
        :form="(url, today, row) => chargeForm(t, url, today, row)"
    />
</template>
