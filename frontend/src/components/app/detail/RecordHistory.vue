<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useLocale } from '@/composables/useLocale';
import {
    type HistoryEntry,
    historyEntities,
    type HistoryType,
    useRecordHistory,
} from '@/composables/useRecordHistory';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';
import RecordTimeline, { type TimelineEntry } from './RecordTimeline.vue';

// Who changed what in a record, folded until it is opened; for any type of
// the history API. Give it the record itself: a new one (after a write)
// reads the open history again.
const props = defineProps<{ type: HistoryType; record: { id: number } }>();
const { t, locale } = useLocale();
const { statusLabel } = useStatusCatalogue();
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

// What the title already says (hidden, restored, the status and is_active
// that follows it) is not listed again.
function listedChanges(entry: HistoryEntry): HistoryEntry['changes'] {
    const moved = entry.changes.some((change) => change.column === 'status');
    return entry.changes.filter(
        ({ column }) =>
            !['is_deleted', 'deleted_at', 'status'].includes(column) &&
            !(moved && column === 'is_active'),
    );
}

function columnName(column: string): string {
    return (
        t(`history.column.${column}` as Parameters<typeof t>[0]) ||
        column.replaceAll('_', ' ')
    );
}

function shown(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return t(value ? 'history.yes' : 'history.no');
    }
    if (typeof value === 'number') {
        return formatNumber(value, locale.value);
    }
    if (typeof value !== 'string') {
        return JSON.stringify(value);
    }
    if (/^\d{4}-\d{2}-\d{2}T/.test(value)) {
        return formatDateTime(value, locale.value);
    }
    return /^\d{4}-\d{2}-\d{2}$/.test(value)
        ? formatDate(value, locale.value, true)
        : value;
}

function title(entry: HistoryEntry): string {
    const move = entry.changes.find((change) => change.column === 'status');
    if (entry.operation !== 'update' || !move) {
        return t(`history.${entry.operation}`);
    }
    const status = (code: unknown) =>
        statusLabel(historyEntities[props.type], String(code));
    return `${status(move.old)} → ${status(move.new)}`;
}

function actor(entry: HistoryEntry): string {
    if (entry.actor === 'user') {
        return entry.changed_by ?? t('history.another_user');
    }
    return entry.actor === 'platform' ? 'GasFlow' : t('history.system');
}

function deviceName(entry: HistoryEntry): string {
    const kind = entry.device_kind;
    return kind && kind !== 'unknown'
        ? t(`history.device.${kind}` as Parameters<typeof t>[0]) || kind
        : '';
}

const timeline = computed<TimelineEntry[]>(() =>
    entries.value.map((entry) => ({
        key: entry.id,
        at: entry.at,
        title: title(entry),
        detail: [
            actor(entry),
            deviceName(entry),
            [entry.ip_city, entry.ip_country].filter(Boolean).join(', '),
        ]
            .filter(Boolean)
            .join(' · '),
        lines: [
            ...listedChanges(entry).map(
                (change) =>
                    `${columnName(change.column)}: ${shown(change.old)} → ${shown(change.new)}`,
            ),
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
