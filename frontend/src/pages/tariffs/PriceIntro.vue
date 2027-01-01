<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { useLocale } from '@/composables/useLocale';
import type { Building } from '../buildings/buildings';

// The top of the three price pages of a building: which building, the pages
// as tabs (links, so the URL keeps the view) and what this one is for.
defineProps<{
    building: string;
    record?: Building;
    current: 'rates' | 'charges' | 'schedule';
}>();
const { t } = useLocale();
const pages = [
    ['rates', 'building-tariffs'],
    ['charges', 'building-charges'],
    ['schedule', 'building-billing-schedule'],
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
    <nav class="detail-tabs" :aria-label="t('navigation.tariffs')">
        <RouterLink
            v-for="[page, name] in pages"
            :key="page"
            :to="{ name, params: { building } }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === page ? 'page' : undefined"
        >
            {{ t(`tariffs.${page}.title`) }}
        </RouterLink>
    </nav>
    <p class="text-sm text-ink-muted">{{ t(`tariffs.${current}.intro`) }}</p>
</template>
