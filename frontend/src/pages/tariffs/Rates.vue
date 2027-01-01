<script setup lang="ts">
import { computed } from 'vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { readJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { formatDateTime, formatNumber } from '@/lib/format';
import { type PriceDifference, summary } from '../billing/priceDifferences';
import PriceList from './PriceList.vue';
import { rateForm } from './tariffForms';
import { type Fact, pricesUrl, type Rate } from './tariffs';

// What a building's gas costs per m³, from which day on (tariff.view).
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const price = (row: Rate): string =>
    formatNumber(Number(row.rate), locale.value, 4);

const columns = computed<TableColumn<Rate>[]>(() => [
    {
        key: 'version_no',
        label: t('tariffs.rates.version'),
        value: (row) => row.version_no,
        type: 'number',
        sortable: true,
    },
    {
        key: 'rate',
        label: t('tariffs.rates.price'),
        value: price,
        sortable: true,
    },
]);

function facts(row: Rate): (Fact | undefined)[] {
    return [
        { label: t('tariffs.rates.price'), value: price(row) },
        {
            label: t('tariffs.rates.version'),
            value: formatNumber(row.version_no, locale.value),
        },
        row.approval_reference
            ? {
                  label: t('tariffs.rates.reference'),
                  value: row.approval_reference,
              }
            : undefined,
        // Null for an approver the reader does not see, such as the vendor's for the owner.
        row.approved_at
            ? {
                  label: t('tariffs.rates.approved_by'),
                  value: `${row.approved_by?.name ?? t('readings.someone')}, ${formatDateTime(row.approved_at, locale.value)}`,
              }
            : undefined,
    ];
}

// What a back-dated rate changes on bills that are already out.
async function consequence(row: Rate): Promise<string | undefined> {
    const answer = (await readJson(
        `${pricesUrl(props.building, 'tariffs')}/${row.id}/price-differences`,
    )) as { data: PriceDifference[] };
    return answer.data.length
        ? `${summary(t, locale.value, answer.data)} ${t('difference.before_approval')}`
        : undefined;
}
</script>

<template>
    <PriceList
        :building="building"
        kind="rates"
        entity="tariff_versions"
        approved="approved"
        :columns="columns"
        :facts="facts"
        :consequence="consequence"
        :then="{
            name: 'building-price-differences',
            params: { building },
        }"
        :form="(url, today, row) => rateForm(t, url, today, row)"
    />
</template>
