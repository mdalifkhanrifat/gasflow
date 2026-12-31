<script setup lang="ts">
import { ArrowLeft, ChevronRight } from '@lucide/vue';
import { computed, nextTick, ref, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import PageHeading from '@/components/app/PageHeading.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';
import AppShell from '@/layouts/AppShell.vue';
import { formatDate, formatNumber } from '@/lib/format';
import { type Building, buildingsUrl } from '../buildings/buildings';
import { dayIn } from '../meters/meters';
import {
    type PeriodMeter,
    periodName,
    periodsUrl,
    type Reading,
    type ReadingPeriod,
} from '../readings/readings';
import MeterForm from './MeterForm.vue';
import { allMeters, collectingPeriod, isOpen, isReturned } from './round';

// Taking the readings of a building on a phone, one meter after another
// (D80-7H). It works in the building of the workspace and asks for one first;
// choosing one loads the page again (App.vue keys it by the workspace).
const { t, locale } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const { building, buildings, loadBuildings, chooseBuilding } = useWorkspace();
const state = ref<'loading' | 'error' | 'ready'>('loading');
const record = ref<Building>();
const period = ref<ReadingPeriod>();
const meters = ref<PeriodMeter[]>([]);
const current = ref<PeriodMeter>();
const search = ref('');
// Said above the next meter: a toast would lie over the buttons of a small phone.
const lastSaved = ref('');

watchEffect(() => {
    document.title = `${t('round.title')} - GasFlow`;
});

async function choose(id: string): Promise<void> {
    if (!id || id === building.value?.id) {
        return;
    }
    try {
        await chooseBuilding(id);
    } catch {
        notify(t('workspace.change_failed'), 'danger');
    }
}

const allowed = computed(() => can('reading.submit'));

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        await loadBuildings();
        if (!building.value) {
            if (buildings.value.length === 1) {
                await chooseBuilding(buildings.value[0]?.id ?? '');
            }
        } else if (allowed.value) {
            const id = building.value.id;
            const [answer, found] = await Promise.all([
                readJson(`${buildingsUrl}/${id}`),
                collectingPeriod(id),
            ]);
            record.value = (answer as { data: Building }).data;
            meters.value = found
                ? await allMeters(`${periodsUrl(id)}/${found.id}`)
                : [];
            period.value = found;
        }
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}
void load();

const url = computed(
    () => `${periodsUrl(building.value?.id ?? '')}/${period.value?.id}`,
);
const inDays = computed(() => {
    const days = period.value?.reading_days;
    const today = dayIn(record.value?.timezone ?? 'Asia/Dhaka');
    return !!days && today >= days.first && today <= days.last;
});
const days = computed(() =>
    t('round.days')
        .replace(
            '{first}',
            formatDate(
                period.value?.reading_days.first ?? '',
                locale.value,
                true,
            ),
        )
        .replace(
            '{last}',
            formatDate(
                period.value?.reading_days.last ?? '',
                locale.value,
                true,
            ),
        ),
);

// What was sent back comes first, then by flat.
const open = computed(() => [
    ...meters.value.filter((item) => isOpen(item) && isReturned(item)),
    ...meters.value.filter((item) => isOpen(item) && !isReturned(item)),
]);
const read = computed(
    () =>
        meters.value.filter((item) => item.reading && !isReturned(item)).length,
);
const progress = computed(() =>
    t('round.progress')
        .replace('{done}', formatNumber(read.value, locale.value))
        .replace('{total}', formatNumber(meters.value.length, locale.value)),
);

const groups = computed(() => {
    const wanted = search.value.trim().toLowerCase();
    const found = meters.value.filter((item) =>
        [item.meter.meter_number, item.flat?.code ?? ''].some((text) =>
            text.toLowerCase().includes(wanted),
        ),
    );
    return (
        [
            ['returned', (item) => isOpen(item) && isReturned(item)],
            ['todo', (item) => isOpen(item) && !isReturned(item)],
            ['done', (item) => !isOpen(item)],
        ] as ['returned' | 'todo' | 'done', (item: PeriodMeter) => boolean][]
    )
        .map(([key, belongs]) => ({ key, items: found.filter(belongs) }))
        .filter(({ items }) => items.length);
});

// The one after it in the list, around to those skipped before.
function after(item: PeriodMeter): PeriodMeter | undefined {
    const at = open.value.indexOf(item);
    return [...open.value.slice(at + 1), ...open.value.slice(0, at)][0];
}

async function show(item: PeriodMeter | undefined): Promise<void> {
    current.value = item;
    await nextTick();
    window.scrollTo({ top: 0 });
}

function saved(reading: Reading, withPhoto: boolean): void {
    const item = current.value;
    if (!item) {
        return;
    }
    const next = after(item);
    item.reading = { ...reading, has_photo: withPhoto || !!reading.photo };
    item.state = 'undecided';
    lastSaved.value = t('round.saved').replace(
        '{meter}',
        item.flat?.code ?? item.meter.meter_number,
    );
    void show(next);
}
</script>

<template>
    <AppShell :page-label="t('round.title')">
        <div class="touch-page mx-auto grid w-full max-w-xl gap-4">
            <PageHeading v-if="!current" :title="t('round.title')" />
            <label v-if="!current && buildings.length" class="grid gap-1.5">
                <span class="text-field-label font-medium text-ink">
                    {{ t(building ? 'round.building' : 'round.choose') }}
                </span>
                <NativeSelect
                    name="building"
                    class="w-full"
                    :model-value="building?.id ?? ''"
                    @update:model-value="(id) => choose(String(id))"
                >
                    <option v-if="!building" value="" disabled></option>
                    <option
                        v-for="option in buildings"
                        :key="option.id"
                        :value="option.id"
                    >
                        {{ option.name }} ({{ option.code }})
                    </option>
                </NativeSelect>
            </label>

            <p role="status" class="text-sm text-success empty:hidden">
                {{ lastSaved }}
            </p>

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
            <template v-else-if="!building">
                <StatePanel
                    v-if="!buildings.length"
                    state="empty"
                    :title="t('round.no_building')"
                />
            </template>
            <StatePanel
                v-else-if="!allowed"
                state="empty"
                :title="t('round.not_here')"
            />
            <StatePanel
                v-else-if="!period"
                state="empty"
                :title="t('round.no_period')"
            />
            <template v-else-if="current">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <button
                        type="button"
                        class="ui-button"
                        @click="show(undefined)"
                    >
                        <ArrowLeft />
                        {{ t('round.list') }}
                    </button>
                    <p class="text-sm text-ink-muted">{{ progress }}</p>
                </div>
                <MeterForm
                    :key="current.placement_id"
                    :url="url"
                    :item="current"
                    :has-next="open.length > 1"
                    @saved="saved"
                    @skip="show(after(current))"
                />
            </template>
            <template v-else>
                <div class="grid gap-1">
                    <p class="text-sm font-semibold text-ink">
                        {{ periodName(period, locale) }}
                    </p>
                    <p class="text-sm text-ink-muted">{{ days }}</p>
                    <p class="text-sm text-ink">
                        {{
                            meters.length && !open.length
                                ? t('round.all_done')
                                : progress
                        }}
                    </p>
                </div>
                <label>
                    <span class="sr-only">{{ t('round.search') }}</span>
                    <UiInput
                        v-model="search"
                        name="search"
                        type="search"
                        class="w-full"
                        :placeholder="t('round.search')"
                    />
                </label>
                <p v-if="!groups.length" class="text-sm text-ink-muted">
                    {{ t('round.none_found') }}
                </p>
                <section
                    v-for="group in groups"
                    :key="group.key"
                    :aria-labelledby="`round-${group.key}`"
                >
                    <h2
                        :id="`round-${group.key}`"
                        class="mb-2 text-panel-title font-semibold text-ink"
                    >
                        {{ t(`round.${group.key}`) }}
                        ({{ formatNumber(group.items.length, locale) }})
                    </h2>
                    <ul
                        class="divide-y divide-line overflow-hidden rounded-panel border border-line bg-surface"
                    >
                        <li
                            v-for="item in group.items"
                            :key="item.placement_id"
                        >
                            <component
                                :is="isOpen(item) && inDays ? 'button' : 'div'"
                                :type="
                                    isOpen(item) && inDays
                                        ? 'button'
                                        : undefined
                                "
                                class="flex min-h-14 w-full items-center gap-3 px-4 py-2 text-left"
                                @click="isOpen(item) && inDays && show(item)"
                            >
                                <span class="min-w-0 grow">
                                    <span
                                        class="block font-semibold break-words text-ink"
                                    >
                                        {{
                                            item.flat?.code ??
                                            t('meters.building_itself')
                                        }}
                                    </span>
                                    <span
                                        class="block text-sm break-words text-ink-muted"
                                    >
                                        {{ item.meter.meter_number }}
                                    </span>
                                </span>
                                <span
                                    v-if="item.reading && !isOpen(item)"
                                    class="grid shrink-0 justify-items-end gap-1"
                                >
                                    <span class="font-semibold tabular-nums">
                                        {{
                                            formatNumber(
                                                Number(
                                                    item.reading
                                                        .current_reading,
                                                ),
                                                locale,
                                                6,
                                            )
                                        }}
                                    </span>
                                    <StatusBadge
                                        entity="meter_readings"
                                        :value="item.reading.status"
                                    />
                                </span>
                                <ChevronRight
                                    v-else-if="isOpen(item) && inDays"
                                    class="shrink-0 text-ink-muted"
                                />
                            </component>
                        </li>
                    </ul>
                </section>
            </template>
        </div>
    </AppShell>
</template>
