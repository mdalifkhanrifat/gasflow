<script setup lang="ts">
import { ArrowLeft, ChevronRight } from '@lucide/vue';
import {
    computed,
    nextTick,
    onUnmounted,
    ref,
    shallowRef,
    watch,
    watchEffect,
} from 'vue';
import { ApiError, assumeClock } from '@/api/client';
import PageHeading from '@/components/app/PageHeading.vue';
import NoticeSwitch from '@/components/app/NoticeSwitch.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useAuth } from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useOnlineStatus } from '@/composables/useOnlineStatus';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import { useUnsent } from '@/composables/useUnsent';
import { useWorkspace } from '@/composables/useWorkspace';
import AppShell from '@/layouts/AppShell.vue';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';
import {
    type Draft,
    dropDraft,
    keepRound,
    keptDraft,
    keptRound,
    type Round,
    type RoundMeter,
    type Unsent,
    withTaken,
} from '@/lib/phoneWork';
import { periodName, type Reading } from '../readings/readings';
import MeterForm from './MeterForm.vue';
import { fetchRound, isOpen, isReadToday, isReturned } from './round';
import UnsentList from './UnsentList.vue';

// Taking the readings of a building on a phone, one meter after another
// (D80-7H), with a connection or without: the meters as last seen show at
// once and again when the server answers. It works in the building of the
// workspace and asks for one first; choosing one loads the page again
// (App.vue keys it by the workspace).
const { t, locale } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const { currentUser } = useAuth();
const { online } = useOnlineStatus();
const { catalogue } = useStatusCatalogue();
const { organization, building, buildings, loadBuildings, chooseBuilding } =
    useWorkspace();
const { unsent, send, hold, onTaken } = useUnsent();
const state = ref<'loading' | 'error' | 'offline' | 'ready'>('loading');
const round = shallowRef<Round>();
// The server did not answer: the meters are those last seen.
const stale = ref(false);
const currentId = ref<number>();
// The phone has no room for the list: without a connection it is not here.
const unkept = ref(false);
const draft = shallowRef<Draft>();
// The meters after the current one, then those skipped before it.
const following = ref<number[]>([]);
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

// What the server took while a list was on its way, which may not have it.
let taken: [Unsent, Reading?][] = [];
let loading = false;
let answeredAt = 0;

async function readRound(user: string, id: string): Promise<void> {
    if (!round.value) {
        const last = await keptRound(user, id).catch(() => undefined);
        if (last) {
            assumeClock(last.clock);
            round.value = last;
            state.value = 'ready';
        }
    }
    taken = [];
    try {
        const found = await fetchRound(user, id);
        round.value =
            found &&
            taken.reduce(
                (all, [item, reading]) => withTaken(all, item, reading),
                found,
            );
        if (round.value) {
            void keepRound(round.value).then(
                () => (unkept.value = false),
                () => (unkept.value = true),
            );
        }
        answeredAt = Date.now();
        stale.value = false;
        state.value = 'ready';
    } catch (error) {
        const answered = error instanceof ApiError && error.status < 500;
        if (answered || !round.value) {
            throw error;
        }
        stale.value = true;
    }
}

async function load(): Promise<void> {
    if (loading) {
        return;
    }
    loading = true;
    if (state.value !== 'ready') {
        state.value = 'loading';
    }
    try {
        const id = building.value?.id;
        const user = currentUser.value?.user.id;
        if (!id) {
            await loadBuildings();
            if (buildings.value.length === 1) {
                await chooseBuilding(buildings.value[0]?.id ?? '');
            }
            state.value = 'ready';
        } else {
            void loadBuildings().catch(() => undefined);
            if (user && allowed.value) {
                await readRound(user, id);
                await restore();
            } else {
                state.value = 'ready';
            }
        }
    } catch (error) {
        state.value = error instanceof ApiError ? 'error' : 'offline';
    } finally {
        loading = false;
    }
}
void load();
watch(online, (now) => now && void load());

// A phone keeps the page open for days: opened again it asks once more.
function refresh(): void {
    const old = Date.now() - answeredAt > 15 * 60_000;
    if (document.visibilityState === 'visible' && round.value && old) {
        void load();
    }
}
document.addEventListener('visibilitychange', refresh);

// A notice was tapped while the page was open: what it tells of is new.
function heard({ data }: MessageEvent<{ type?: string } | undefined>): void {
    if (data?.type === 'notice-opened') {
        void load();
    }
}
navigator.serviceWorker?.addEventListener('message', heard);

const stop = onTaken((item, reading) => {
    taken.push([item, reading]);
    if (round.value) {
        round.value = withTaken(round.value, item, reading);
    }
});
onUnmounted(() => {
    stop();
    hold();
    document.removeEventListener('visibilitychange', refresh);
    navigator.serviceWorker?.removeEventListener('message', heard);
});

const meters = computed(() => round.value?.meters ?? []);
const inDays = computed(() => !!round.value && isReadToday(round.value));
const days = computed(() => {
    const { first = '', last = '' } = round.value?.period.reading_days ?? {};
    return t('round.days')
        .replace('{first}', formatDate(first, locale.value, true))
        .replace('{last}', formatDate(last, locale.value, true));
});

// What waits on this phone, by meter.
const waiting = computed(
    () =>
        new Map(
            unsent.value
                .filter(
                    (item) =>
                        item.building.id === round.value?.building.id &&
                        item.period === round.value.period.id,
                )
                .map((item) => [item.placement, item]),
        ),
);
const asks = (item: RoundMeter): boolean =>
    isOpen(item) && !waiting.value.has(item.placement_id);

// What was sent back comes first, then by flat.
const open = computed(() => [
    ...meters.value.filter((item) => asks(item) && isReturned(item)),
    ...meters.value.filter((item) => asks(item) && !isReturned(item)),
]);
const read = computed(
    () =>
        meters.value.filter(
            (item) =>
                waiting.value.has(item.placement_id) ||
                (item.reading && !isReturned(item)),
        ).length,
);
const refused = computed(
    () => unsent.value.filter((item) => item.refusal).length,
);
const progress = computed(() =>
    t('round.progress')
        .replace('{done}', formatNumber(read.value, locale.value))
        .replace('{total}', formatNumber(meters.value.length, locale.value)),
);

const groups = computed(() => {
    const wanted = search.value.trim().toLowerCase();
    const found = meters.value.filter(
        (item) =>
            !waiting.value.has(item.placement_id) &&
            [item.meter.meter_number, item.flat?.code ?? ''].some((text) =>
                text.toLowerCase().includes(wanted),
            ),
    );
    return (
        [
            ['returned', (item) => isOpen(item) && isReturned(item)],
            ['todo', (item) => isOpen(item) && !isReturned(item)],
            ['done', (item) => !isOpen(item)],
        ] as ['returned' | 'todo' | 'done', (item: RoundMeter) => boolean][]
    )
        .map(([key, belongs]) => ({ key, items: found.filter(belongs) }))
        .filter(({ items }) => items.length);
});

const current = computed(() =>
    meters.value.find((item) => item.placement_id === currentId.value),
);
const next = computed(() =>
    following.value.find(
        (id) =>
            id !== currentId.value &&
            open.value.some((item) => item.placement_id === id),
    ),
);

// Back at the meter where the page was cut off.
async function restore(): Promise<void> {
    const found =
        round.value && (await keptDraft(round.value).catch(() => undefined));
    const meter = meters.value.find(
        (item) => item.placement_id === found?.placement,
    );
    if (found && meter && isOpen(meter) && inDays.value && !currentId.value) {
        await show(found.placement, found);
    }
}

async function show(id: number | undefined, written?: Draft): Promise<void> {
    draft.value = written;
    const ids = open.value.map((item) => item.placement_id);
    const at = id === undefined ? -1 : ids.indexOf(id);
    following.value = [...ids.slice(at + 1), ...ids.slice(0, Math.max(at, 0))];
    currentId.value = id;
    // What is open here is not sent meanwhile.
    hold(id === undefined ? undefined : waiting.value.get(id)?.id);
    void send();
    await nextTick();
    if (!written) {
        void dropDraft().catch(() => undefined);
    }
    window.scrollTo({ top: 0 });
}

const canChange = (item: Unsent): boolean =>
    waiting.value.get(item.placement)?.id === item.id &&
    meters.value.some(
        (meter) =>
            meter.placement_id === item.placement &&
            (item.sent !== null || (inDays.value && isOpen(meter))),
    );

function saved(where: 'server' | 'phone'): void {
    const item = current.value;
    if (!item) {
        return;
    }
    lastSaved.value = t(
        where === 'server' ? 'round.saved' : 'round.saved_here',
    ).replace('{meter}', item.flat?.code ?? item.meter.meter_number);
    void show(next.value);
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

            <p
                v-else-if="!current && building"
                class="font-medium break-words text-ink"
            >
                {{ building.name }}
            </p>

            <NoticeSwitch v-if="!current && online" />
            <p v-if="!online" role="status" class="text-sm text-warning">
                {{ t('round.offline') }}
            </p>
            <p role="status" class="text-sm text-success empty:hidden">
                {{ lastSaved }}
            </p>
            <p
                v-if="current && refused"
                role="status"
                class="text-sm text-danger"
            >
                {{
                    t('round.refused').replace(
                        '{count}',
                        formatNumber(refused, locale),
                    )
                }}
            </p>
            <UnsentList
                v-if="!current"
                :can-change="canChange"
                @change="(item) => show(item.placement)"
            />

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
                v-else-if="state === 'offline'"
                state="empty"
                :title="t('round.needs_connection')"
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
                v-else-if="!round"
                state="empty"
                :title="t('round.no_period')"
            />
            <template v-else-if="current && organization">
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
                    :round="round"
                    :organization="organization.id"
                    :item="current"
                    :waiting="waiting.get(current.placement_id)"
                    :draft="draft"
                    :has-next="next !== undefined"
                    @saved="saved"
                    @skip="show(next)"
                />
            </template>
            <template v-else>
                <div class="grid gap-1">
                    <p class="text-sm font-semibold text-ink">
                        {{ periodName(round.period, locale) }}
                    </p>
                    <p class="text-sm text-ink-muted">{{ days }}</p>
                    <p v-if="unkept" role="status" class="text-sm text-warning">
                        {{ t('round.list_not_kept') }}
                    </p>
                    <p v-if="stale" class="text-sm text-ink-muted">
                        {{
                            t('round.seen_at').replace(
                                '{time}',
                                formatDateTime(round.seen_at, locale),
                            )
                        }}
                    </p>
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
                                @click="
                                    isOpen(item) &&
                                    inDays &&
                                    show(item.placement_id)
                                "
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
                                        v-if="catalogue.meter_readings"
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
