<script setup lang="ts">
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import { amountUsed, type Unbilled } from './billing';

// The meters of a month that get no bill, each with its reason.
defineProps<{ meters: readonly Unbilled[] }>();
const { t, locale } = useLocale();
</script>

<template>
    <DashboardPanel
        v-if="meters.length"
        :title="`${t('cycle.unbilled')} (${formatNumber(meters.length, locale)})`"
        :subtitle="t('cycle.unbilled_hint')"
    >
        <ul class="grid gap-1 px-4 pb-4 text-sm break-words">
            <li v-for="meter in meters" :key="meter.meter_number">
                <span class="font-semibold">{{ meter.meter_number }}</span>
                · {{ meter.flat ?? t('meters.building_itself') }} ·
                {{ t(`cycle.reason.${meter.reason}`) }}
                <template v-if="meter.consumption !== null">
                    · {{ amountUsed(meter.consumption, 'm3', locale) }}
                </template>
            </li>
        </ul>
    </DashboardPanel>
</template>
