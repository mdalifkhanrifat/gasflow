<script setup lang="ts">
import { computed, ref, shallowRef, useTemplateRef } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDate, formatNumber } from '@/lib/format';
import PriceIntro from './PriceIntro.vue';
import PriceSheet from './PriceSheet.vue';
import { scheduleForm } from './tariffForms';
import {
    type Fact,
    pricesUrl,
    type Schedule,
    usePricedBuilding,
    whenOn,
} from './tariffs';

// How often a building is billed, each row from its day until the next. A
// change is a new row; one that no bill was made under can be removed.
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const title = computed(() => t('tariffs.schedule.title'));
const { record, today } = usePricedBuilding(props.building, title);
const url = pricesUrl(props.building, 'billing-settings');
const sheet = useTemplateRef('sheet');
const shown = shallowRef<Schedule>();
const decides = ref(false);
const busy = ref(false);
const refusal = ref('');

const number = (value: number): string => formatNumber(value, locale.value);

const columns = computed<TableColumn<Schedule>[]>(() => [
    {
        key: 'effective_from',
        label: t('tariffs.from'),
        value: (row) => row.effective_from,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    { key: 'applies', label: t('tariffs.applies'), value: applies },
    {
        key: 'frequency',
        label: t('tariffs.schedule.frequency'),
        value: (row) => t(`tariffs.frequency.${row.frequency}`),
    },
    {
        key: 'days',
        label: t('tariffs.schedule.starts'),
        value: days,
    },
    {
        key: 'due_after_days',
        label: t('tariffs.schedule.due'),
        value: (row) => (row.frequency === 'off' ? '' : row.due_after_days),
        type: 'number',
    },
]);

// The days of the month a bill's period starts on.
function days(row: Schedule): string {
    return row.frequency === 'off'
        ? ''
        : [row.cycle_start_day, row.second_start_day]
              .filter((day) => day !== null)
              .map(number)
              .join(', ');
}

const source = useWholeListSource<Schedule>(
    url,
    () => columns.value,
    (meta) => {
        decides.value = meta.decides === true;
    },
);

// Each runs until the next one's first day.
function applies(row: Schedule): string {
    const next = source
        .changes()
        .map((other) => other.effective_from)
        .filter((from) => from > row.effective_from)
        .sort()[0];
    const when = whenOn(today(), row.effective_from, null);
    return t(
        `tariffs.when.${when === 'now' && next !== undefined && next <= today() ? 'over' : when}`,
    );
}

const createRecord = computed<RecordCreateDefinition | undefined>(() => {
    if (!decides.value) {
        return undefined;
    }
    const form = scheduleForm(t, url, today());
    return {
        ...form,
        save: async (values) => {
            await form.save(values);
            await source.refresh();
        },
    };
});

const facts = computed<Fact[]>(() =>
    shown.value
        ? columns.value
              .filter((column) => column.type !== 'date')
              .map((column) => ({
                  label: column.label,
                  value: String(column.value(shown.value!)),
              }))
              .filter((fact) => fact.value !== '')
        : [],
);

function open(row: Schedule): void {
    shown.value = row;
    refusal.value = '';
    sheet.value?.open();
}

async function remove(): Promise<void> {
    const row = shown.value;
    if (!row || busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        await writeJson(`${url}/${row.id}`, {}, 'DELETE');
        sheet.value?.close();
        notify(t('module.saved'));
        await source.refresh();
    } catch (error) {
        refusal.value =
            (error instanceof ApiValidationError && error.firstMessage) ||
            t('module.save_failed');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <ModuleListing
        export-filename="billing-schedule.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
        :view-record="open"
    >
        <template #intro>
            <PriceIntro
                :building="building"
                :record="record"
                current="schedule"
            />
        </template>
    </ModuleListing>
    <PriceSheet
        ref="sheet"
        :title="shown ? formatDate(shown.effective_from, locale, true) : title"
        :facts="facts"
        :works="decides ? ['remove'] : []"
        :label="() => t('tariffs.work.remove')"
        :busy="busy"
        :refusal="refusal"
        @work="remove"
    />
</template>
