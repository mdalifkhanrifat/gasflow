<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { readJson } from '@/api/client';
import RecordTimeline from '@/components/app/detail/RecordTimeline.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatNumber } from '@/lib/format';
import {
    dayIn,
    hasEnded,
    type Meter,
    type MeterHistory,
    type MeterPlacement,
    type MeterWork,
} from './meters';

// One meter: its details, where it sat and what happened to it, and from
// here the work on it (place, take out, replace, remove). The page opens
// the form of the work, as it also saves it.
const props = defineProps<{
    // Base of the building's meters.
    url: string;
    timezone: string;
    manages: boolean;
    typeName: (code: string) => string;
}>();
const emit = defineEmits<{
    work: [work: MeterWork, meter: Meter, history: MeterHistory];
}>();
const { t, locale } = useLocale();
const dialog = useTemplateRef('dialog');
const meter = ref<Meter>();
const history = ref<MeterHistory>();
const state = ref<'loading' | 'error' | 'ready'>('loading');
let request = 0;

const reading = (value: string | null): string =>
    value === null ? '–' : formatNumber(Number(value), locale.value);

const facts = computed(() => {
    const row = meter.value;
    return row
        ? [
              {
                  label: t('meters.type'),
                  value: props.typeName(row.meter_type),
              },
              { label: t('meters.serial'), value: row.serial_number ?? '–' },
              { label: t('meters.factor'), value: reading(row.meter_factor) },
              {
                  label: t('meters.initial_reading'),
                  value: reading(row.initial_reading),
              },
              { label: t('meters.rollover'), value: reading(row.rollover_max) },
          ]
        : [];
});

const works = computed<MeterWork[]>(() => {
    const row = meter.value;
    if (!row || !props.manages || hasEnded(row)) {
        return [];
    }
    if (row.placement) {
        return ['end', 'replace', 'remove'];
    }
    return row.status === 'active' ? ['place', 'remove'] : ['remove'];
});

const day = (value: string): string => formatDate(value, locale.value, true);

function daysOf(placement: MeterPlacement): string {
    return placement.valid_to
        ? `${day(placement.valid_from)} – ${day(placement.valid_to)}`
        : t('meters.since').replace('{day}', day(placement.valid_from));
}

const events = computed(() =>
    (history.value?.events ?? []).map((event) => ({
        key: String(event.id),
        at: dayIn(props.timezone, event.event_at),
        title: t(`meters.event.${event.event_type}`),
        detail:
            event.reading === null
                ? undefined
                : `${t('meters.reading')}: ${reading(event.reading)}`,
        lines: event.reason ? [event.reason] : [],
    })),
);

async function load(row: Meter): Promise<void> {
    const current = ++request;
    state.value = 'loading';
    try {
        const answer = (await readJson(`${props.url}/${row.id}/history`)) as {
            data: MeterHistory;
        };
        if (current === request) {
            history.value = answer.data;
            state.value = 'ready';
        }
    } catch {
        if (current === request) {
            state.value = 'error';
        }
    }
}

function open(row: Meter): void {
    meter.value = row;
    history.value = undefined;
    dialog.value?.open();
    void load(row);
}

function start(work: MeterWork): void {
    if (meter.value && history.value) {
        dialog.value?.close();
        emit('work', work, meter.value, history.value);
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="meter-sheet-title"
        layout="sheet"
        :title="meter?.meter_number ?? t('meters.title')"
        :description="t('meters.sheet_description')"
    >
        <template v-if="meter">
            <div class="mb-4 flex items-center gap-2">
                <StatusBadge entity="meters" :value="meter.status" />
            </div>
            <dl class="mb-5 grid gap-3 sm:grid-cols-2">
                <div v-for="fact in facts" :key="fact.label">
                    <dt class="text-field-label text-ink-muted">
                        {{ fact.label }}
                    </dt>
                    <dd class="text-field-output font-medium text-ink">
                        {{ fact.value }}
                    </dd>
                </div>
            </dl>
            <StatePanel
                v-if="state === 'loading'"
                state="loading"
                :title="t('module.loading')"
            />
            <StatePanel
                v-else-if="state === 'error'"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="load(meter)">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <div v-else class="grid gap-5">
                <div v-if="works.length" class="flex flex-wrap gap-2">
                    <button
                        v-for="work in works"
                        :key="work"
                        type="button"
                        class="ui-button"
                        @click="start(work)"
                    >
                        {{ t(`meters.work.${work}`) }}
                    </button>
                </div>
                <section aria-labelledby="meter-placements">
                    <h3 id="meter-placements" class="mb-2 font-semibold">
                        {{ t('meters.placements') }}
                    </h3>
                    <p
                        v-if="!history?.placements.length"
                        class="text-sm text-ink-muted"
                    >
                        {{ t('meters.never_placed') }}
                    </p>
                    <ul v-else class="grid gap-3 text-sm">
                        <li
                            v-for="placement in history.placements"
                            :key="placement.id"
                        >
                            <p class="font-medium text-ink">
                                {{
                                    placement.flat?.code ??
                                    t('meters.building_itself')
                                }}
                            </p>
                            <p class="text-ink-muted">
                                {{ daysOf(placement) }}
                            </p>
                            <p class="text-ink-muted">
                                {{ t('meters.opening_reading') }}:
                                {{ reading(placement.opening_reading) }} ·
                                {{ t('meters.closing_reading') }}:
                                {{ reading(placement.closing_reading) }}
                            </p>
                            <p
                                v-if="placement.note"
                                class="break-words text-ink-muted"
                            >
                                {{ placement.note }}
                            </p>
                        </li>
                    </ul>
                </section>
                <section v-if="events.length" aria-labelledby="meter-events">
                    <h3 id="meter-events" class="mb-2 font-semibold">
                        {{ t('meters.events') }}
                    </h3>
                    <RecordTimeline :entries="events" />
                </section>
            </div>
        </template>
    </FormDialog>
</template>
