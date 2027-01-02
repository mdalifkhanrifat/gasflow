<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatMoney, formatMonth } from '@/lib/format';
import type { MonthMoney } from '../dashboard';

// What was billed and collected by month; the highest bar fills the chart.
const props = defineProps<{ months: MonthMoney[] }>();
const { locale, t } = useLocale();
const bars = computed(() => {
    const short = new Intl.DateTimeFormat(
        locale.value === 'bn' ? 'bn-BD' : 'en-GB',
        { month: 'short', timeZone: 'UTC' },
    );
    const top = Math.max(
        1,
        ...props.months.flatMap((month) => [
            Number(month.billed),
            Number(month.collected),
        ]),
    );
    const bar = (month: MonthMoney, side: 'billed' | 'collected') => {
        const amount = Number(month[side]);
        const label =
            side === 'billed' ? 'dashboard.invoiced' : 'dashboard.collected';
        return {
            height: `${Math.max(0, (amount / top) * 100)}%`,
            title: `${formatMonth(month.month, locale.value)} · ${t(label)}: ${formatMoney(amount, locale.value)}`,
        };
    };
    return props.months.map((month) => ({
        key: month.month,
        label: short.format(new Date(`${month.month}-01`)),
        billed: bar(month, 'billed'),
        collected: bar(month, 'collected'),
    }));
});
</script>

<template>
    <figure class="px-4 pb-4">
        <div class="overflow-x-auto">
            <div
                class="chart-grid grid h-44 min-w-104 grid-cols-12 gap-2 border-b border-line px-1"
            >
                <div
                    v-for="bar in bars"
                    :key="bar.key"
                    class="flex min-w-0 items-end gap-0.5"
                >
                    <div
                        role="img"
                        class="basis-1/2 rounded-t-sm bg-chart-secondary"
                        :style="{ height: bar.billed.height }"
                        :title="bar.billed.title"
                        :aria-label="bar.billed.title"
                    ></div>
                    <div
                        role="img"
                        class="basis-1/2 rounded-t-sm bg-chart-primary"
                        :style="{ height: bar.collected.height }"
                        :title="bar.collected.title"
                        :aria-label="bar.collected.title"
                    ></div>
                </div>
            </div>
            <div
                class="grid min-w-104 grid-cols-12 gap-2 px-1 pt-2 text-center text-chart-label text-ink-muted"
            >
                <span v-for="bar in bars" :key="bar.key">{{ bar.label }}</span>
            </div>
        </div>
        <figcaption class="mt-4 flex flex-wrap gap-4 text-xs text-ink-muted">
            <span class="flex items-center gap-1.5">
                <i
                    class="size-2 rounded-full bg-chart-secondary"
                    aria-hidden="true"
                ></i
                >{{ t('dashboard.invoiced') }}
            </span>
            <span class="flex items-center gap-1.5">
                <i
                    class="size-2 rounded-full bg-chart-primary"
                    aria-hidden="true"
                ></i
                >{{ t('dashboard.collected') }}
            </span>
        </figcaption>
    </figure>
</template>
