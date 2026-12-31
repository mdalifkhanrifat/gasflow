<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import RecordTimeline from '@/components/app/detail/RecordTimeline.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useAuth } from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatDateTime, formatNumber } from '@/lib/format';
import { hasEnded } from '../meters/meters';
import type { PeriodMeter, Reading, ReadingWork } from './readings';

// The reading of one meter in a period: its numbers, photo, decisions and
// correction. Approving and the photo happen here; for other work the page
// opens the form, as it also saves it.
const props = defineProps<{
    // Base of the period's readings.
    url: string;
    periodStatus?: string;
    typeName: (code: string) => string;
}>();
const emit = defineEmits<{
    work: [work: ReadingWork, row: PeriodMeter, reading?: Reading];
    changed: [];
}>();
const { t, locale } = useLocale();
const { can } = useCan();
const { currentUser } = useAuth();
const { statusLabel } = useStatusCatalogue();
const dialog = useTemplateRef('dialog');
const file = useTemplateRef<HTMLInputElement>('file');
const row = ref<PeriodMeter>();
const reading = ref<Reading>();
const state = ref<'loading' | 'error' | 'ready'>('loading');
const busy = ref(false);
// Shown in the sheet: a toast would lie behind it.
const refusal = ref('');
let request = 0;

const number = (value: string): string =>
    formatNumber(Number(value), locale.value);
const moment = (value: string): string => formatDateTime(value, locale.value);
const nameOf = (person: { name: string } | null): string =>
    person?.name ?? t('readings.someone');

const facts = computed(() => {
    const item = row.value;
    const read = reading.value;
    return item
        ? [
              {
                  label: t('meters.type'),
                  value: props.typeName(item.meter.meter_type),
              },
              {
                  label: t('meters.place'),
                  value: item.flat?.code ?? t('meters.building_itself'),
              },
              ...(read
                  ? [
                        {
                            label: t('readings.previous'),
                            value: number(read.previous_reading),
                        },
                        {
                            label: t('readings.current'),
                            value: number(read.current_reading),
                        },
                        {
                            label: t('readings.usage'),
                            value: number(read.consumption),
                        },
                        {
                            label: t('meters.factor'),
                            value: number(read.meter_factor),
                        },
                        {
                            label: t('readings.taken_at'),
                            value: moment(read.taken_at),
                        },
                        {
                            label: t('readings.submitted_by'),
                            value: `${nameOf(read.submitted_by)}, ${moment(read.submitted_at)}`,
                        },
                        ...(read.note
                            ? [{ label: t('meters.note'), value: read.note }]
                            : []),
                    ]
                  : []),
          ]
        : [];
});

const collecting = computed(() => props.periodStatus === 'collecting');
const submits = computed(() => collecting.value && can('reading.submit'));

const decides = computed(
    () =>
        reading.value?.status === 'submitted' &&
        (collecting.value || props.periodStatus === 'review') &&
        can('meter_reading.approve'),
);
// One's own reading is approved by another, unless one may also revise.
const ownReading = computed(
    () =>
        !can('meter_reading.revise') &&
        reading.value?.submitted_by?.id === currentUser.value?.user.id,
);

const works = computed<ReadingWork[]>(() => {
    const read = reading.value;
    if (!row.value) {
        return [];
    }
    const ended = hasEnded(row.value.meter);
    if (!read) {
        return submits.value && !ended ? ['submit'] : [];
    }
    if (read.status === 'approved') {
        return collecting.value && can('meter_reading.revise') && !ended
            ? ['correct']
            : [];
    }
    return [
        ...(submits.value && read.status === 'correction_requested'
            ? ['resubmit' as const]
            : []),
        ...(decides.value ? (['send_back', 'reject'] as const) : []),
    ];
});

const takesPhoto = computed(
    () =>
        submits.value &&
        ['submitted', 'correction_requested'].includes(
            reading.value?.status ?? '',
        ),
);

// A changed photo has the same address; its time makes the browser ask again.
const photoUrl = computed(() =>
    reading.value?.photo
        ? `${props.url}/${reading.value.id}/photo?at=${encodeURIComponent(reading.value.photo.uploaded_at)}`
        : undefined,
);

const decisions = computed(() =>
    (reading.value?.decisions ?? []).map((item, index) => ({
        key: String(index),
        at: item.decided_at,
        title: statusLabel('meter_readings', item.decision),
        detail: nameOf(item.decided_by),
        lines: item.reason ? [item.reason] : [],
    })),
);

const corrections = computed(() =>
    (reading.value?.corrections ?? []).map((item, index) => ({
        key: String(index),
        at: item.corrected_at,
        title: `${t('readings.current')}: ${number(item.current_reading)}`,
        detail: nameOf(item.corrected_by),
        lines: [item.reason],
    })),
);

const replaced = computed(() => {
    const item = reading.value?.replaces;
    return item
        ? [
              {
                  key: String(item.id),
                  at: item.corrected_at,
                  title: `${t('readings.current')}: ${number(item.current_reading)}`,
                  detail: nameOf(item.corrected_by),
                  lines: item.reason ? [item.reason] : [],
              },
          ]
        : [];
});

async function load(item: PeriodMeter): Promise<void> {
    const current = ++request;
    if (!item.reading) {
        state.value = 'ready';
        return;
    }
    state.value = 'loading';
    try {
        const answer = (await readJson(`${props.url}/${item.reading.id}`)) as {
            data: Reading;
        };
        if (current === request) {
            reading.value = answer.data;
            state.value = 'ready';
        }
    } catch {
        if (current === request) {
            state.value = 'error';
        }
    }
}

function open(item: PeriodMeter): void {
    row.value = item;
    reading.value = undefined;
    refusal.value = '';
    dialog.value?.open();
    void load(item);
}

function start(work: ReadingWork): void {
    if (row.value) {
        dialog.value?.close();
        emit('work', work, row.value, reading.value);
    }
}

// Writes to the shown reading; the answer is the reading as it is now.
async function write(
    path: string,
    data: object,
    method: 'POST' | 'PUT',
): Promise<void> {
    const shown = reading.value;
    if (!shown || busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        const answer = (await writeJson(
            `${props.url}/${shown.id}/${path}`,
            data,
            method,
        )) as { data: Reading };
        // Another meter may have been opened meanwhile.
        if (reading.value?.id === shown.id) {
            reading.value = answer.data;
        }
        emit('changed');
    } catch (error) {
        if (reading.value?.id === shown.id) {
            refusal.value =
                (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed');
        }
    } finally {
        busy.value = false;
    }
}

async function sendPhoto(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const photo = input.files?.[0];
    if (photo) {
        const data = new FormData();
        data.set('photo', photo);
        await write('photo', data, 'POST');
    }
    // The same file can then be chosen again.
    input.value = '';
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="reading-sheet-title"
        layout="sheet"
        :title="row?.meter.meter_number ?? t('readings.title')"
        :description="t('readings.sheet_description')"
    >
        <template v-if="row">
            <div class="mb-4 flex flex-wrap items-center gap-2">
                <StatusBadge
                    v-if="reading"
                    entity="meter_readings"
                    :value="reading.status"
                />
                <p v-else-if="!row.reading" class="text-sm text-ink-muted">
                    {{ t('readings.state.missing') }}
                </p>
            </div>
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
                <button type="button" class="ui-button" @click="load(row)">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <div v-else class="grid gap-5">
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div v-for="fact in facts" :key="fact.label">
                        <dt class="text-field-label text-ink-muted">
                            {{ fact.label }}
                        </dt>
                        <dd
                            class="text-field-output font-medium break-words text-ink"
                        >
                            {{ fact.value }}
                        </dd>
                    </div>
                </dl>
                <p v-if="reading?.rolled_over" class="text-sm text-ink-muted">
                    {{ t('readings.rolled_over') }}
                </p>
                <p
                    v-if="!reading && hasEnded(row.meter)"
                    class="text-sm text-ink-muted"
                >
                    {{ t('readings.meter_ended') }}
                </p>
                <p v-if="decides && ownReading" class="text-sm text-ink-muted">
                    {{ t('readings.own_reading') }}
                </p>
                <div
                    v-if="works.length || decides"
                    class="flex flex-wrap gap-2"
                >
                    <button
                        v-if="decides && !ownReading"
                        type="button"
                        class="ui-button ui-button-primary"
                        :disabled="busy"
                        @click="
                            write('decision', { decision: 'approved' }, 'PUT')
                        "
                    >
                        {{ t('readings.work.approve') }}
                    </button>
                    <button
                        v-for="work in works"
                        :key="work"
                        type="button"
                        class="ui-button"
                        :disabled="busy"
                        @click="start(work)"
                    >
                        {{ t(`readings.work.${work}`) }}
                    </button>
                </div>
                <p v-if="refusal" role="alert" class="text-sm text-danger">
                    {{ refusal }}
                </p>
                <section v-if="reading" aria-labelledby="reading-photo">
                    <h3 id="reading-photo" class="mb-2 font-semibold">
                        {{ t('readings.photo') }}
                    </h3>
                    <a
                        v-if="photoUrl"
                        :href="photoUrl"
                        target="_blank"
                        rel="noopener"
                        :aria-label="t('readings.photo_open')"
                        class="block w-fit"
                    >
                        <img
                            :src="photoUrl"
                            :alt="
                                t('readings.photo_of').replace(
                                    '{meter}',
                                    row.meter.meter_number,
                                )
                            "
                            class="max-h-72 max-w-full rounded-panel border border-line"
                        />
                    </a>
                    <p v-else class="text-sm text-ink-muted">
                        {{ t('readings.no_photo') }}
                    </p>
                    <template v-if="takesPhoto">
                        <input
                            ref="file"
                            type="file"
                            name="photo"
                            accept="image/jpeg,image/png,image/webp"
                            hidden
                            @change="sendPhoto"
                        />
                        <button
                            type="button"
                            class="ui-button mt-2"
                            :disabled="busy"
                            @click="file?.click()"
                        >
                            {{
                                t(
                                    reading.photo
                                        ? 'readings.photo_change'
                                        : 'readings.photo_add',
                                )
                            }}
                        </button>
                        <p class="mt-1 text-field-hint text-ink-muted">
                            {{ t('readings.photo_hint') }}
                        </p>
                    </template>
                </section>
                <section
                    v-if="decisions.length"
                    aria-labelledby="reading-decisions"
                >
                    <h3 id="reading-decisions" class="mb-2 font-semibold">
                        {{ t('readings.decisions') }}
                    </h3>
                    <RecordTimeline :entries="decisions" />
                </section>
                <section
                    v-if="replaced.length"
                    aria-labelledby="reading-replaces"
                >
                    <h3 id="reading-replaces" class="mb-2 font-semibold">
                        {{ t('readings.replaces') }}
                    </h3>
                    <RecordTimeline :entries="replaced" />
                </section>
                <section
                    v-if="corrections.length"
                    aria-labelledby="reading-corrections"
                >
                    <h3 id="reading-corrections" class="mb-2 font-semibold">
                        {{ t('readings.corrected_to') }}
                    </h3>
                    <RecordTimeline :entries="corrections" />
                </section>
            </div>
        </template>
    </FormDialog>
</template>
