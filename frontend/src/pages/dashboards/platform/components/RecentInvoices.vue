<script setup lang="ts">
import { computed } from 'vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney } from '@/lib/format';
import type { RecentBill } from '../dashboard';

defineProps<{ bills: RecentBill[] }>();
const { locale, t } = useLocale();
const columns = computed(() => [
    { label: t('dashboard.invoice') },
    { label: t('dashboard.customer') },
    { label: t('dashboard.amount'), align: 'end' as const },
    { label: t('dashboard.due') },
    { label: t('dashboard.status') },
]);
</script>

<template>
    <DataTable
        :label="t('dashboard.recent')"
        :columns="columns"
        :rows="bills"
        :row-key="(row) => row.id"
    >
        <template #default="{ row }">
            <th scope="row" class="text-start font-semibold whitespace-nowrap">
                <RouterLink
                    :to="{
                        name: 'building-invoice',
                        params: { building: row.building.id, invoice: row.id },
                    }"
                    class="underline"
                    >{{ row.number }}</RouterLink
                >
            </th>
            <td class="whitespace-nowrap">
                {{ row.customer
                }}<span class="mt-0.5 block text-ink-muted">{{
                    [row.building.name, row.flat].filter(Boolean).join(' · ')
                }}</span>
            </td>
            <td class="text-end whitespace-nowrap tabular-nums">
                {{ formatMoney(Number(row.total), locale) }}
            </td>
            <td class="whitespace-nowrap">
                {{ row.due_at ? formatDate(row.due_at, locale) : '–' }}
            </td>
            <td class="whitespace-nowrap">
                <StatusBadge entity="invoices" :value="row.status" compact />
            </td>
        </template>
    </DataTable>
</template>
