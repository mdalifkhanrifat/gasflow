<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import {
    computed,
    nextTick,
    ref,
    useTemplateRef,
    watch,
    watchEffect,
} from 'vue';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import RecordTimeline from '@/components/app/detail/RecordTimeline.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import { formatDate, formatNumber } from '@/lib/format';
import AppShell from '@/layouts/AppShell.vue';
import { type Building, buildingsUrl } from '../buildings/buildings';
import {
    periodName,
    periodsUrl,
    type ReadingPeriod,
    settledPeriods,
} from '../readings/readings';
import {
    type Decision,
    type PeriodBalance,
    type Reconciliation,
    reconciliationUrl,
} from './reconciliation';

// The main meter of a building against its other meters, one reading period
// at a time (D80-7G). reconciliation.view reads it; meta.manages allows
// making and deciding one. The server works out and checks every number.
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const { can } = useCan();
const { statusLabel } = useStatusCatalogue();
const { notify } = useToast();
const noteDialog = useTemplateRef('noteDialog');
const noteForm = ref<RecordCreateDefinition>();
const record = ref<Building>();
const periods = ref<ReadingPeriod[]>([]);
const periodId = ref('');
const balance = ref<PeriodBalance>();
const manages = ref(false);
const state = ref<'loading' | 'error' | 'ready'>('loading');
const busy = ref(false);
const refusal = ref('');
let request = 0;

const url = computed(() => reconciliationUrl(props.building, periodId.value));
const current = computed(() => balance.value?.reconciliation);
const waits = computed(() => current.value?.status === 'pending_review');

watchEffect(() => {
    document.title =
        [t('reconciliation.title'), record.value?.name]
            .filter(Boolean)
            .join(' - ') + ' - GasFlow';
});

async function loadBuilding(): Promise<void> {
    try {
        const answer = (await readJson(
            `${buildingsUrl}/${props.building}`,
        )) as { data: Building };
        record.value = answer.data;
    } catch {
        // The panel below says that nothing can be loaded.
    }
}
void loadBuilding();

async function loadBalance(): Promise<void> {
    const mine = ++request;
    state.value = 'loading';
    refusal.value = '';
    try {
        const answer = (await readJson(url.value)) as {
            data: PeriodBalance;
            meta: { manages?: boolean };
        };
        if (mine === request) {
            balance.value = answer.data;
            manages.value = answer.meta.manages === true;
            state.value = 'ready';
        }
    } catch {
        if (mine === request) {
            state.value = 'error';
        }
    }
}

// The newest period that can be reconciled is shown first.
async function load(): Promise<void> {
    if (periodId.value) {
        return loadBalance();
    }
    state.value = 'loading';
    try {
        const answer = (await readJson(
            `${periodsUrl(props.building)}?per_page=100`,
        )) as { data: ReadingPeriod[] };
        periods.value = answer.data.filter(
            ({ status }) => status !== 'cancelled',
        );
        const first =
            periods.value.find(({ status }) =>
                settledPeriods.includes(status),
            ) ?? periods.value[0];
        if (first) {
            periodId.value = String(first.id);
        } else {
            state.value = 'ready';
        }
    } catch {
        state.value = 'error';
    }
}
void load();
watch(periodId, () => void loadBalance());

const number = (value: string | null): string =>
    value === null ? '–' : formatNumber(Number(value), locale.value);
const percent = (value: number): string =>
    `${formatNumber(value, locale.value)}%`;

const figures = computed(() => {
    const item = balance.value;
    return item && !item.blocker
        ? [
              {
                  label: t('reconciliation.main').replace(
                      '{meter}',
                      item.main_meter?.meter_number ?? '',
                  ),
                  value: number(item.main_consumption),
              },
              {
                  label: t('reconciliation.others'),
                  value: number(item.submeter_total),
              },
              {
                  label: t('reconciliation.variance'),
                  value: number(item.variance),
              },
              {
                  label: t('reconciliation.percent'),
                  value:
                      item.variance_percent === null
                          ? '–'
                          : percent(Number(item.variance_percent)),
              },
          ]
        : [];
});

const verdict = computed(() =>
    t(
        balance.value?.within_tolerance
            ? 'reconciliation.within'
            : 'reconciliation.above',
    ).replace('{percent}', percent(balance.value?.tolerance_percent ?? 0)),
);

// What the numbers count without a reading, and the meters whose use they
// lack, with those the server left unnamed.
const named = computed(() =>
    (['unread_use', 'missing', 'ended'] as const)
        .map((key) => {
            const { total = 0, meters = [] } = balance.value?.[key] ?? {};
            return {
                key,
                total,
                unnamed: total - meters.length,
                meters: meters.map((meter) =>
                    [
                        meter.meter_number,
                        meter.flat ?? t('meters.building_itself'),
                        ...(meter.last_day
                            ? [formatDate(meter.last_day, locale.value, true)]
                            : []),
                        ...(meter.consumption
                            ? [
                                  t('reconciliation.used').replace(
                                      '{amount}',
                                      number(meter.consumption),
                                  ),
                              ]
                            : []),
                    ].join(' · '),
                ),
            };
        })
        .filter(({ total }) => total > 0),
);

const entry = (item: Reconciliation) => ({
    key: String(item.id),
    at: item.decided_at ?? item.made_at,
    title: statusLabel('meter_reconciliations', item.status),
    detail: item.decided_at
        ? (item.decided_by?.name ?? t('readings.someone'))
        : undefined,
    lines: item.note ? [item.note] : [],
});
const history = computed(() =>
    [
        ...(balance.value?.rejected ?? []),
        ...(current.value ? [current.value] : []),
    ].map(entry),
);

// A write answers with the balance as it is now; the period may have been
// changed meanwhile.
async function send(
    path: string,
    data: object,
    method: 'POST' | 'PUT',
): Promise<void> {
    const wanted = periodId.value;
    const answer = (await writeJson(`${url.value}${path}`, data, method)) as {
        data: PeriodBalance;
    };
    if (wanted === periodId.value) {
        balance.value = answer.data;
    }
}

async function act(work: () => Promise<void>): Promise<void> {
    if (busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        await work();
        notify(t('module.saved'));
    } catch (error) {
        refusal.value =
            (error instanceof ApiValidationError && error.firstMessage) ||
            t('module.save_failed');
    } finally {
        busy.value = false;
    }
}

const make = (): Promise<void> => act(() => send('', {}, 'POST'));
const accept = (): Promise<void> =>
    act(() => send('/decision', { decision: 'accepted' }, 'PUT'));

async function decideWithNote(
    decision: Exclude<Decision, 'accepted'>,
): Promise<void> {
    noteForm.value = {
        label: t(`reconciliation.work.${decision}`),
        description: verdict.value,
        fields: [{ name: 'note', label: t('reconciliation.note') }],
        save: (values) => send('/decision', { ...values, decision }, 'PUT'),
    };
    await nextTick();
    await noteDialog.value?.open();
}
</script>

<template>
    <AppShell :page-label="t('reconciliation.title')">
        <div class="grid gap-4">
            <PageHeading
                :title="t('reconciliation.title')"
                :description="t('reconciliation.intro')"
            />
            <div class="flex flex-wrap items-center gap-3">
                <RouterLink :to="{ name: 'buildings' }" class="ui-button">
                    <ArrowLeft />
                    {{ t('buildings.title') }}
                </RouterLink>
                <p v-if="record" class="text-sm text-ink-muted">
                    {{ record.name }} ({{ record.code }})
                </p>
            </div>
            <div
                v-if="periods.length"
                class="flex flex-wrap items-center gap-2"
            >
                <label class="min-w-0">
                    <span class="sr-only">{{ t('readings.period') }}</span>
                    <NativeSelect
                        v-model="periodId"
                        name="period"
                        class="ui-control-compact max-w-full"
                    >
                        <option
                            v-for="item in periods"
                            :key="item.id"
                            :value="String(item.id)"
                        >
                            {{ periodName(item, locale) }}
                        </option>
                    </NativeSelect>
                </label>
                <StatusBadge
                    v-if="state === 'ready' && current"
                    entity="meter_reconciliations"
                    :value="current.status"
                />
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
                <button type="button" class="ui-button" @click="load">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <StatePanel
                v-else-if="!balance"
                state="empty"
                :title="t('readings.no_period')"
            />
            <template v-else>
                <StatePanel
                    v-if="balance.blocker"
                    state="empty"
                    :title="t(`reconciliation.blocker.${balance.blocker}`)"
                >
                    <RouterLink
                        v-if="can('reading.view')"
                        :to="{
                            name: 'building-readings',
                            params: { building },
                        }"
                        class="ui-button"
                    >
                        {{ t('readings.title') }}
                    </RouterLink>
                </StatePanel>
                <template v-else>
                    <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <StatCard
                            v-for="figure in figures"
                            :key="figure.label"
                            :label="figure.label"
                            :value="figure.value"
                        />
                    </dl>
                    <p class="text-sm text-ink">{{ verdict }}</p>
                    <p v-if="balance.supplied" class="text-sm text-ink-muted">
                        {{
                            t('reconciliation.supplied')
                                .replace(
                                    '{verified}',
                                    number(balance.supplied.verified),
                                )
                                .replace(
                                    '{unverified}',
                                    number(balance.supplied.unverified),
                                )
                        }}
                    </p>
                    <div
                        v-if="manages && (!current || waits)"
                        class="flex flex-wrap gap-2"
                    >
                        <button
                            v-if="!current"
                            type="button"
                            class="ui-button ui-button-primary"
                            :disabled="busy"
                            @click="make"
                        >
                            {{ t('reconciliation.work.make') }}
                        </button>
                        <template v-else>
                            <button
                                v-if="balance.within_tolerance"
                                type="button"
                                class="ui-button ui-button-primary"
                                :disabled="busy"
                                @click="accept"
                            >
                                {{ t('reconciliation.work.accepted') }}
                            </button>
                            <button
                                v-else
                                type="button"
                                class="ui-button ui-button-primary"
                                :disabled="busy"
                                @click="decideWithNote('adjusted')"
                            >
                                {{ t('reconciliation.work.adjusted') }}
                            </button>
                            <button
                                type="button"
                                class="ui-button"
                                :disabled="busy"
                                @click="decideWithNote('rejected')"
                            >
                                {{ t('reconciliation.work.rejected') }}
                            </button>
                        </template>
                    </div>
                    <p v-if="refusal" role="alert" class="text-sm text-danger">
                        {{ refusal }}
                    </p>
                </template>

                <DashboardPanel
                    v-for="group in named"
                    :key="group.key"
                    :title="`${t(`reconciliation.${group.key}`)} (${formatNumber(group.total, locale)})`"
                    :subtitle="t(`reconciliation.${group.key}_hint`)"
                >
                    <ul class="grid gap-1 px-4 pb-4 text-sm break-words">
                        <li v-for="meter in group.meters" :key="meter">
                            {{ meter }}
                        </li>
                        <li v-if="group.unnamed > 0" class="text-ink-muted">
                            {{
                                t('reconciliation.more').replace(
                                    '{count}',
                                    formatNumber(group.unnamed, locale),
                                )
                            }}
                        </li>
                    </ul>
                </DashboardPanel>
                <section
                    v-if="history.length"
                    aria-labelledby="reconciliation-history"
                >
                    <h2
                        id="reconciliation-history"
                        class="mb-2 text-panel-title font-semibold text-ink"
                    >
                        {{ t('reconciliation.history') }}
                    </h2>
                    <RecordTimeline :entries="history" />
                </section>
            </template>
        </div>
        <RecordCreateDialog
            v-if="noteForm"
            ref="noteDialog"
            title-id="reconciliation-note-title"
            :definition="noteForm"
            @created="notify(t('module.saved'))"
        />
    </AppShell>
</template>
