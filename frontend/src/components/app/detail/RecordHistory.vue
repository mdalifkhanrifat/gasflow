<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { useHistoryText } from '@/composables/useHistoryText';
import {
    historyEntities,
    type HistoryType,
    useRecordHistory,
} from '@/composables/useRecordHistory';
import RecordTimeline, { type TimelineEntry } from './RecordTimeline.vue';

// Who changed what in a record, folded until it is opened; for any type of
// the history API. Give it the record itself: a new one (after a write)
// reads the open history again.
const props = defineProps<{ type: HistoryType; record: { id: number } }>();
const { t } = useLocale();
const { entries, loading, failed, hasMore, load, more, clear } =
    useRecordHistory(
        () => props.type,
        () => props.record.id,
    );
const opened = ref(false);

function toggled(event: Event): void {
    opened.value = (event.target as HTMLDetailsElement).open;
    if (opened.value) {
        void load();
    }
}

watch(
    () => props.record,
    (record, previous) => {
        if (record.id !== previous.id) {
            clear();
        }
        if (opened.value) {
            void load();
        }
    },
);

const { listedChanges, changeText, title, detail } = useHistoryText();

const timeline = computed<TimelineEntry[]>(() =>
    entries.value.map((entry) => ({
        key: entry.id,
        at: entry.at,
        title: title(entry, historyEntities[props.type]),
        detail: detail(entry),
        lines: [
            ...listedChanges(entry).map((change) => changeText(change)),
            ...(entry.reason
                ? [t('history.reason').replace('{reason}', () => entry.reason!)]
                : []),
        ],
    })),
);
</script>

<template>
    <details class="text-sm" @toggle="toggled">
        <summary class="cursor-pointer font-semibold">
            {{ t('history.title') }}
        </summary>
        <div class="mt-2 grid gap-2">
            <RecordTimeline v-if="timeline.length" :entries="timeline" />
            <p v-if="loading" role="status" class="text-ink-muted">
                {{ t('module.loading') }}
            </p>
            <div
                v-else-if="failed"
                class="flex flex-wrap items-center gap-3"
                role="alert"
            >
                <span>{{ t('history.load_failed') }}</span>
                <button
                    type="button"
                    class="ui-button"
                    @click="entries.length ? more() : load()"
                >
                    {{ t('module.retry') }}
                </button>
            </div>
            <div v-else-if="hasMore">
                <button type="button" class="ui-button" @click="more">
                    {{ t('history.more') }}
                </button>
            </div>
            <p v-else-if="!timeline.length" class="text-ink-muted">
                {{ t('history.empty') }}
            </p>
        </div>
    </details>
</template>
