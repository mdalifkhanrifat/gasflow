<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { formatMonth } from '@/lib/format';
import { serverTableSource } from '@/lib/tableQuery';
import type { LedgerAccount } from './ledger';

// The entries of one account in a month, the latest first (ledger.close);
// each opens the bill or payment it was written for.
interface Entry {
    id: number;
    day: string;
    kind:
        | 'invoice'
        | 'invoice_write_off'
        | 'credit_note'
        | 'payment'
        | 'payment_allocation'
        | 'refund';
    reversed: boolean;
    number: string | null;
    customer: string | null;
    building: { id: string; name: string } | null;
    invoice_id: string | null;
    payment_id: string | null;
    debit: string;
    credit: string;
}

const props = defineProps<{
    month: string;
    account: LedgerAccount['purpose'];
}>();
const { t, locale } = useLocale();
const title = computed(() => t(`ledger.accounts.${props.account}`));
const list = serverTableSource(
    `/api/v1/ledger/accounts/${encodeURIComponent(props.account)}/entries?month=${props.month}`,
    (item) => item as Entry,
);

function kind(entry: Entry): string {
    const name = t(`ledger.kind.${entry.kind}`);
    return entry.reversed ? t('ledger.reversed').replace('{kind}', name) : name;
}
function link(entry: Entry): RouteLocationRaw | undefined {
    if (!entry.building) {
        return undefined;
    }
    const building = entry.building.id;
    if (entry.payment_id) {
        return {
            name: 'building-payment',
            params: { building, payment: entry.payment_id },
        };
    }
    return entry.invoice_id
        ? {
              name: 'building-invoice',
              params: { building, invoice: entry.invoice_id },
          }
        : undefined;
}

const columns = computed<TableColumn<Entry>[]>(() => [
    {
        key: 'number',
        label: t('ledger.entry_number'),
        value: (row) => row.number ?? '',
    },
    { key: 'kind', label: t('account.entry'), value: kind },
    {
        key: 'day',
        label: t('account.day'),
        value: (row) => row.day,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'customer',
        label: t('module.customer'),
        value: (row) => row.customer ?? '',
    },
    {
        key: 'building',
        label: t('topbar.building'),
        value: (row) => row.building?.name ?? '',
    },
    {
        key: 'debit',
        label: t('ledger.debit'),
        value: (row) => (Number(row.debit) ? Number(row.debit) : ''),
        type: 'money',
        sortable: true,
    },
    {
        key: 'credit',
        label: t('ledger.credit'),
        value: (row) => (Number(row.credit) ? Number(row.credit) : ''),
        type: 'money',
        sortable: true,
    },
]);
</script>

<template>
    <ModuleListing
        export-filename="ledger.csv"
        :title="title"
        :columns="columns"
        :source="list"
        :row-key="(row) => String(row.id)"
        :row-link="link"
    >
        <template #intro>
            <div class="flex flex-wrap items-center gap-3">
                <RouterLink
                    :to="{ name: 'ledger', query: { month } }"
                    class="ui-button"
                >
                    <ArrowLeft />
                    {{ t('ledger.trial_balance') }}
                </RouterLink>
                <p class="text-sm text-ink-muted">
                    {{ formatMonth(month, locale) }}
                </p>
            </div>
        </template>
    </ModuleListing>
</template>
