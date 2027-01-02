<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { useLocale } from '@/composables/useLocale';
import type { Building } from '../buildings/buildings';

// The top of the billing pages of a building: which building, and its months,
// its bills, their payments, corrections, installments and messages as tabs (links, so the URL keeps the view).
defineProps<{
    building: string;
    record?: Building;
    current:
        | 'cycles'
        | 'invoices'
        | 'payments'
        | 'refunds'
        | 'price_differences'
        | 'credit_notes'
        | 'objections'
        | 'installments'
        | 'customer_messages';
}>();
const { t } = useLocale();
const pages = [
    ['cycles', 'building-billing-cycles'],
    ['invoices', 'building-invoices'],
    ['payments', 'building-payments'],
    ['refunds', 'building-refunds'],
    ['price_differences', 'building-price-differences'],
    ['credit_notes', 'building-credit-notes'],
    ['objections', 'building-disputes'],
    ['installments', 'building-installations'],
    ['customer_messages', 'building-customer-messages'],
] as const;
</script>

<template>
    <div class="flex flex-wrap items-center gap-3">
        <RouterLink :to="{ name: 'buildings' }" class="ui-button">
            <ArrowLeft />
            {{ t('buildings.title') }}
        </RouterLink>
        <p v-if="record" class="text-sm text-ink-muted">
            {{ record.name }} ({{ record.code }})
        </p>
    </div>
    <nav class="detail-tabs" :aria-label="t('navigation.billing')">
        <RouterLink
            v-for="[page, name] in pages"
            :key="page"
            :to="{ name, params: { building } }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === page ? 'page' : undefined"
        >
            {{ t(`navigation.${page}`) }}
        </RouterLink>
    </nav>
</template>
