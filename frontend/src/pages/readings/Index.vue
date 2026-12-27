<script setup lang="ts">
import { ArrowLeft, Pencil } from '@lucide/vue';
import {
    computed,
    nextTick,
    ref,
    useTemplateRef,
    watch,
    watchEffect,
} from 'vue';
import { readJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import { formatDate, formatMonth, formatNumber } from '@/lib/format';
import { serverTableSource, type TableSource } from '@/lib/tableQuery';
import { type Building, buildingsUrl } from '../buildings/buildings';
import { type MeterType, meterTypesUrl } from '../meter-types/meterTypes';
import { hasEnded } from '../meters/meters';
import { movePeriodForm, openPeriodForm, readingForm } from './readingForms';
import {
    type PeriodMeter,
    periodMovePermissions,
    periodsUrl,
    type Reading,
    type ReadingPeriod,
    type ReadingProgress,
    readingStates,
    type ReadingWork,
    settledPeriods,
} from './readings';
import ReadingSheet from './ReadingSheet.vue';

// The meters to read in one period of a building, with their readings
// (D80-7G). reading.view there reads them; meta.manages of the periods
// allows opening and moving them, and useCan() tells which work on a reading
// is offered. The server checks each again.
const props = defineProps<{ building: string }>();
const language = useLocale();
const { t, locale } = language;
const { can } = useCan();
const { nextStatuses, statusLabel } = useStatusCatalogue();
const { notify } = useToast();
const listing = useTemplateRef('listing');
const sheet = useTemplateRef('sheet');
const workDialog = useTemplateRef('workDialog');
const working = ref<RecordCreateDefinition>();
const record = ref<Building>();
const types = ref<MeterType[]>([]);
const periods = ref<ReadingPeriod[]>([]);
const periodId = ref('');
const progress = ref<ReadingProgress>();
const manages = ref(false);
const loaded = ref(false);
const url = periodsUrl(props.building);
const timezone = computed(() => record.value?.timezone ?? 'Asia/Dhaka');
const period = computed(() =>
    periods.value.find(({ id }) => String(id) === periodId.value),
);
const readingsUrl = computed(() => `${url}/${periodId.value}/readings`);

watchEffect(() => {
    document.title =
        [t('readings.title'), record.value?.name].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

async function loadBuilding(): Promise<void> {
    try {
        const answer = (await readJson(
            `${buildingsUrl}/${props.building}`,
        )) as { data: Building };
        record.value = answer.data;
    } catch {
        // The list below says that the building cannot be opened.
    }
}
void loadBuilding();

async function loadTypes(): Promise<void> {
    try {
        const answer = (await readJson(meterTypesUrl)) as { data: MeterType[] };
        types.value = answer.data;
    } catch {
        // The list then shows the codes.
    }
}
void loadTypes();

// A switched-off type is not sent to everyone; its code stands in for it.
function typeName(code: string): string {
    const type = types.value.find((item) => item.code === code);
    return type?.name[locale.value] ?? type?.name.en ?? code;
}

const day = (value: string): string => formatDate(value, locale.value, true);

const periodName = (item: ReadingPeriod): string =>
    `${formatMonth(`${item.year}-${String(item.month).padStart(2, '0')}`, locale.value)} (${day(item.starts_on)} – ${day(item.ends_on)})`;

// The newest that was not cancelled: the one the next follows on.
const latest = computed(() =>
    periods.value.find(({ status }) => status !== 'cancelled'),
);

async function loadProgress(): Promise<void> {
    const wanted = periodId.value;
    let counted: ReadingProgress | undefined;
    if (wanted) {
        try {
            const answer = (await readJson(`${url}/${wanted}`)) as {
                meta: { meters: ReadingProgress };
            };
            counted = answer.meta.meters;
        } catch {
            // The list stands without the numbers.
        }
    }
    if (wanted === periodId.value) {
        progress.value = counted;
    }
}

async function loadPeriods(): Promise<void> {
    const answer = (await readJson(`${url}?per_page=100`)) as {
        data: ReadingPeriod[];
        meta: { manages?: boolean };
    };
    periods.value = answer.data;
    manages.value = answer.meta.manages === true;
    loaded.value = true;
    if (!period.value) {
        periodId.value = String((latest.value ?? answer.data[0])?.id ?? '');
    }
    void loadProgress();
}

// The list waits for the periods, read again after each write.
let ready: Promise<void> | undefined;
const source: TableSource<PeriodMeter> = {
    load: async (query) => {
        ready ??= loadPeriods().catch((error: unknown) => {
            ready = undefined;
            throw error;
        });
        await ready;
        return periodId.value
            ? serverTableSource(
                  `${url}/${periodId.value}/meters`,
                  (item) => item as PeriodMeter,
              ).load(query)
            : { rows: [], total: 0, page: 1, lastPage: 1 };
    },
};

watch(periodId, (_, before) => {
    // The first one is chosen while the list is already loading.
    if (before) {
        progress.value = undefined;
        void loadProgress();
        listing.value?.restart();
    }
});

function refresh(): void {
    ready = undefined;
    listing.value?.reload();
}

const columns = computed<TableColumn<PeriodMeter>[]>(() => [
    {
        key: 'meter_number',
        label: t('meters.number'),
        value: (row) => row.meter.meter_number,
        sortable: true,
    },
    {
        key: 'flat',
        label: t('meters.place'),
        value: (row) => row.flat?.code ?? t('meters.building_itself'),
        sortable: true,
    },
    {
        key: 'meter_type',
        label: t('meters.type'),
        value: (row) => typeName(row.meter.meter_type),
    },
    {
        key: 'previous_reading',
        label: t('readings.previous'),
        value: (row) => row.reading?.previous_reading ?? '',
        type: 'number',
    },
    {
        key: 'current_reading',
        label: t('readings.current'),
        value: (row) => row.reading?.current_reading ?? '',
        type: 'number',
    },
    {
        key: 'consumption',
        label: t('readings.usage'),
        value: (row) => row.reading?.consumption ?? '',
        type: 'number',
    },
    {
        key: 'photo',
        label: t('readings.photo'),
        value: (row) =>
            row.reading
                ? t(row.reading.has_photo ? 'readings.yes' : 'readings.no')
                : '',
    },
    {
        key: 'state',
        label: t('module.status'),
        value: (row) =>
            row.reading
                ? statusLabel('meter_readings', row.reading.status)
                : t('readings.state.missing'),
    },
]);

const filters = computed(() => [
    {
        key: 'state',
        label: t('readings.all_states'),
        options: readingStates.map((state) => ({
            value: state,
            label: t(`readings.state.${state}`),
        })),
    },
    {
        key: 'meter_type',
        label: t('readings.all_types'),
        options: types.value.map(({ code }) => ({
            value: code,
            label: typeName(code),
        })),
    },
]);

const counts = computed(() =>
    progress.value
        ? (['expected', 'read', 'missing', 'undecided'] as const).map(
              (key) => ({
                  key,
                  label: t(`readings.count.${key}`),
                  value: formatNumber(progress.value?.[key] ?? 0, locale.value),
              }),
          )
        : [],
);

const opensNext = computed(
    () =>
        loaded.value &&
        manages.value &&
        (!latest.value || settledPeriods.includes(latest.value.status)),
);

const moves = computed(() =>
    period.value && manages.value
        ? nextStatuses('reading_periods', period.value.status).filter(
              ({ code }) => can(periodMovePermissions[code]),
          )
        : [],
);

const takes = (row: PeriodMeter): boolean =>
    !row.reading &&
    !hasEnded(row.meter) &&
    period.value?.status === 'collecting' &&
    can('reading.submit');

async function openWork(definition: RecordCreateDefinition): Promise<void> {
    working.value = definition;
    await nextTick();
    await workDialog.value?.open();
}

function openPeriod(): void {
    void openWork(
        openPeriodForm(
            language,
            url,
            timezone.value,
            latest.value,
            (opened) => {
                periods.value = [opened, ...periods.value];
                periodId.value = String(opened.id);
            },
        ),
    );
}

function movePeriod(): void {
    if (period.value) {
        void openWork(
            movePeriodForm(
                language,
                `${url}/${period.value.id}`,
                periodName(period.value),
                moves.value,
            ),
        );
    }
}

function startWork(
    work: ReadingWork,
    row: PeriodMeter,
    reading?: Reading,
): void {
    void openWork(
        readingForm(
            language,
            work,
            readingsUrl.value,
            timezone.value,
            row,
            reading,
        ),
    );
}

function worked(): void {
    notify(t('module.saved'));
    refresh();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="readings.csv"
        :title="t('readings.title')"
        :columns="columns"
        :source="source"
        :filters="filters"
        :row-key="(row) => String(row.placement_id)"
        :view-record="(row) => sheet?.open(row)"
    >
        <template #intro>
            <div class="flex flex-wrap items-center gap-3">
                <RouterLink :to="{ name: 'buildings' }" class="ui-button">
                    <ArrowLeft />
                    {{ t('buildings.title') }}
                </RouterLink>
                <p v-if="record" class="text-sm text-ink-muted">
                    {{ record.name }} ({{ record.code }})
                </p>
            </div>
            <div v-if="loaded" class="flex flex-wrap items-center gap-2">
                <label v-if="periods.length" class="min-w-0">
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
                            {{ periodName(item) }}
                        </option>
                    </NativeSelect>
                </label>
                <p v-else class="text-sm text-ink-muted">
                    {{ t('readings.no_period') }}
                </p>
                <StatusBadge
                    v-if="period"
                    entity="reading_periods"
                    :value="period.status"
                />
                <button
                    v-if="moves.length"
                    type="button"
                    class="ui-button"
                    @click="movePeriod"
                >
                    {{ t('readings.move_period') }}
                </button>
                <button
                    v-if="opensNext"
                    type="button"
                    class="ui-button ui-button-primary"
                    @click="openPeriod"
                >
                    {{ t('readings.open_period') }}
                </button>
            </div>
            <dl
                v-if="counts.length"
                class="flex flex-wrap gap-x-6 gap-y-1 text-sm"
            >
                <div
                    v-for="count in counts"
                    :key="count.key"
                    class="flex gap-1.5"
                >
                    <dt class="text-ink-muted">{{ count.label }}</dt>
                    <dd class="font-semibold text-ink tabular-nums">
                        {{ count.value }}
                    </dd>
                </div>
            </dl>
            <p
                v-if="period && period.status === 'open'"
                class="text-sm text-ink-muted"
            >
                {{ t('readings.not_collecting') }}
            </p>
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="takes(row)"
                type="button"
                class="table-action"
                :title="t('readings.work.submit')"
                :aria-label="`${t('readings.work.submit')}: ${row.meter.meter_number}`"
                @click="startWork('submit', row)"
            >
                <Pencil />
            </button>
        </template>
    </ModuleListing>
    <ReadingSheet
        ref="sheet"
        :url="readingsUrl"
        :period-status="period?.status"
        :type-name="typeName"
        @work="startWork"
        @changed="refresh"
    />
    <RecordCreateDialog
        v-if="working"
        ref="workDialog"
        title-id="reading-work-title"
        :definition="working"
        @created="worked"
    />
</template>
