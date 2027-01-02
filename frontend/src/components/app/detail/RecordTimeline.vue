<script setup lang="ts">
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatDateTime } from '@/lib/format';

export interface TimelineEntry {
    key: string;
    // ISO date, or date-time (shown with its time of day).
    at: string;
    title: string;
    detail?: string;
    // One per changed field, for example.
    lines?: readonly string[];
    // Further lines, folded under their heading.
    more?: { title: string; lines: readonly string[] };
}

// What happened, in the order given: to a record (RecordHistory.vue) or in the
// whole organization (pages/history).
defineProps<{ entries: readonly TimelineEntry[] }>();
const { locale } = useLocale();
</script>

<template>
    <ol class="record-timeline">
        <li
            v-for="entry in entries"
            :key="entry.key"
            class="record-timeline-item"
        >
            <time :datetime="entry.at" class="text-ink-muted">{{
                entry.at.includes('T')
                    ? formatDateTime(entry.at, locale)
                    : formatDate(entry.at, locale, true)
            }}</time>
            <p class="font-semibold text-ink">{{ entry.title }}</p>
            <p v-if="entry.detail" class="text-ink-muted">{{ entry.detail }}</p>
            <ul v-if="entry.lines?.length" class="grid gap-0.5 break-words">
                <li v-for="line in entry.lines" :key="line">{{ line }}</li>
            </ul>
            <details v-if="entry.more">
                <summary class="cursor-pointer text-ink-muted">
                    {{ entry.more.title }}
                </summary>
                <ul class="grid gap-0.5 break-words">
                    <li v-for="line in entry.more.lines" :key="line">
                        {{ line }}
                    </li>
                </ul>
            </details>
        </li>
    </ol>
</template>
