<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatNumber } from '@/lib/format';
import type { BillStatus } from '../dashboard';

const props = defineProps<{ statuses: Record<BillStatus, number> }>();
const { locale, t } = useLocale();
const { statusLabel } = useStatusCatalogue();
const colors = [
    ['paid', 'success'],
    ['partially_paid', 'primary'],
    ['issued', 'neutral'],
    ['overdue', 'warning'],
] as const;
const total = computed(() =>
    Object.values(props.statuses).reduce((sum, count) => sum + count, 0),
);
// Each status its share of the ring, one after another.
const ring = computed(() => {
    let from = 0;
    const parts = colors.map(([status, color]) => {
        const start = from;
        from += (props.statuses[status] / (total.value || 1)) * 100;
        return `var(--chart-${color}) ${start}% ${from}%`;
    });
    return `conic-gradient(${parts.join(', ')}, var(--chart-neutral) ${from}%)`;
});
</script>

<template>
    <div
        class="flex flex-wrap items-center justify-center gap-x-6 gap-y-4 px-4 pt-5 pb-7"
    >
        <div
            class="grid size-34 shrink-0 place-items-center rounded-full p-5"
            :style="{ background: ring }"
        >
            <div
                class="grid size-full place-content-center rounded-full bg-surface text-center"
            >
                <strong class="text-xl font-bold text-ink">{{
                    formatNumber(total, locale)
                }}</strong>
                <span class="text-xs text-ink-muted">{{
                    t('dashboard.invoices')
                }}</span>
            </div>
        </div>
        <ul class="grid min-w-32 gap-2.5 text-xs text-ink-muted">
            <li
                v-for="[status, color] in colors"
                :key="status"
                class="flex items-center gap-2"
            >
                <i
                    :style="{ background: `var(--chart-${color})` }"
                    class="size-2 rounded-full"
                    aria-hidden="true"
                ></i>
                <span class="grow">{{ statusLabel('invoices', status) }}</span>
                <b class="text-ink">{{
                    formatNumber(statuses[status], locale)
                }}</b>
            </li>
        </ul>
    </div>
</template>
