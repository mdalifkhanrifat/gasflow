<script setup lang="ts" generic="Row extends PriceRow">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { type RouteLocationRaw, useRouter } from 'vue-router';
import { ApiValidationError, writeJson } from '@/api/client';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDate } from '@/lib/format';
import { serverTableSource } from '@/lib/tableQuery';
import PriceIntro from './PriceIntro.vue';
import PriceSheet from './PriceSheet.vue';
import { lastDayForm, withdrawForm } from './tariffForms';
import {
    type Fact,
    isRunning,
    type PriceRow,
    pricesUrl,
    usePricedBuilding,
} from './tariffs';

// The rates or the charges of a building: drafted, approved, withdrawn.
const props = defineProps<{
    building: string;
    kind: 'rates' | 'charges';
    entity: string;
    // The status approving moves a draft to.
    approved: string;
    // Between the name and the days.
    columns: readonly TableColumn<Row>[];
    facts: (row: Row) => readonly (Fact | undefined)[];
    form: (url: string, today: string, row?: Row) => RecordCreateDefinition;
    // What approving a draft also does, asked before it, and the page where
    // that goes on; undefined: nothing.
    consequence?: (row: Row) => Promise<string | undefined>;
    then?: RouteLocationRaw;
    filters?: readonly {
        key: string;
        label: string;
        options: readonly { value: string; label: string }[];
    }[];
}>();
type Work = 'approve' | 'edit' | 'last_day' | 'withdraw' | 'discard';
const { t, locale } = useLocale();
const { notify } = useToast();
const router = useRouter();
const confirm = useTemplateRef('confirm');
const title = computed(() => t(`tariffs.${props.kind}.title`));
const { record, today, whenLabel } = usePricedBuilding(props.building, title);
const url = pricesUrl(
    props.building,
    props.kind === 'rates' ? 'tariffs' : 'charge-rules',
);
const listing = useTemplateRef('listing');
const sheet = useTemplateRef('sheet');
const workDialog = useTemplateRef('workDialog');
const working = ref<RecordCreateDefinition>();
// Not ref<Row>(): Vue would unwrap the generic type.
const shownId = ref<number>();
const rows = new Map<number, Row>();
const version = ref(0);
const shown = computed(() => {
    void version.value;
    return shownId.value === undefined ? undefined : rows.get(shownId.value);
});
const manages = ref(false);
const decides = ref(false);
const busy = ref(false);
const refusal = ref('');

const source = serverTableSource(
    url,
    (item) => item as Row,
    (meta) => {
        manages.value = meta.manages === true;
        decides.value = meta.decides === true;
    },
);

const applies = (row: Row): string =>
    isRunning(row) ? whenLabel(row.effective_from, row.effective_to) : '';

const allColumns = computed<TableColumn<Row>[]>(() => [
    { key: 'name', label: t('tariffs.name'), value: (row) => row.name },
    ...props.columns,
    {
        key: 'effective_from',
        label: t('tariffs.from'),
        value: (row) => row.effective_from,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'effective_to',
        label: t('tariffs.to'),
        value: (row) => row.effective_to ?? '',
        type: 'date',
        includeYear: true,
    },
    { key: 'applies', label: t('tariffs.applies'), value: applies },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: props.entity,
        sortable: true,
    },
]);

const createRecord = computed(() =>
    manages.value ? props.form(url, today()) : undefined,
);

const shownFacts = computed<Fact[]>(() => {
    const row = shown.value;
    if (!row) {
        return [];
    }
    const days: Fact[] = [
        {
            label: t('tariffs.from'),
            value: formatDate(row.effective_from, locale.value, true),
        },
        {
            label: t('tariffs.to'),
            value: row.effective_to
                ? formatDate(row.effective_to, locale.value, true)
                : t('tariffs.no_end'),
        },
    ];
    return [
        ...props.facts(row).filter((fact) => fact !== undefined),
        ...days,
        ...(isRunning(row)
            ? [{ label: t('tariffs.applies'), value: applies(row) }]
            : []),
    ];
});

const works = computed<Work[]>(() => {
    const row = shown.value;
    if (row?.status === 'draft' && manages.value) {
        return [
            ...(decides.value ? ['approve' as const] : []),
            'edit',
            'discard',
        ];
    }
    return row && isRunning(row) && decides.value
        ? [
              ...(props.kind === 'charges' ? ['last_day' as const] : []),
              'withdraw',
          ]
        : [];
});

const hint = computed(() =>
    shown.value?.status === 'draft' && manages.value
        ? t(decides.value ? 'tariffs.approve_hint' : 'tariffs.draft_hint')
        : undefined,
);

function open(row: Row): void {
    rows.set(row.id, row);
    shownId.value = row.id;
    version.value++;
    refusal.value = '';
    sheet.value?.open();
}

async function approve(row: Row): Promise<void> {
    if (busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    let asked = false;
    try {
        const consequence = await props.consequence?.(row);
        // Closed, or another one opened meanwhile.
        if (consequence && shownId.value === row.id) {
            asked = true;
            sheet.value?.close();
            if (
                !(await confirm.value?.ask({
                    title: t('tariffs.work.approve'),
                    message: consequence,
                    confirm: t('tariffs.work.approve'),
                }))
            ) {
                sheet.value?.open();
                return;
            }
        }
        const answer = (await writeJson(`${url}/${row.id}/status`, {
            status: props.approved,
        })) as { data: Row };
        rows.set(row.id, answer.data);
        version.value++;
        listing.value?.reload();
        if (asked && props.then) {
            notify(t('module.saved'));
            await router.push(props.then);
        }
    } catch (error) {
        if (asked) {
            sheet.value?.open();
        }
        // Another one may have been opened meanwhile.
        if (shownId.value === row.id) {
            refusal.value =
                (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed');
        }
    } finally {
        busy.value = false;
    }
}

async function start(work: Work): Promise<void> {
    const row = shown.value;
    if (!row) {
        return;
    }
    if (work === 'approve') {
        await approve(row);
        return;
    }
    sheet.value?.close();
    working.value =
        work === 'edit'
            ? props.form(url, today(), row)
            : work === 'last_day'
              ? lastDayForm(t, url, row)
              : withdrawForm(t, url, row);
    await nextTick();
    await workDialog.value?.open();
}

function worked(): void {
    notify(t('module.saved'));
    listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        :export-filename="`${kind}.csv`"
        :title="title"
        :columns="allColumns"
        :source="source"
        :filters="filters"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
        :view-record="open"
    >
        <template #intro>
            <PriceIntro :building="building" :record="record" :current="kind" />
        </template>
    </ModuleListing>
    <PriceSheet
        ref="sheet"
        :title="shown?.name ?? title"
        :status="shown && { entity, value: shown.status }"
        :facts="shownFacts"
        :works="works"
        :hint="hint"
        :label="(work) => t(`tariffs.work.${work}`)"
        :busy="busy"
        :refusal="refusal"
        @work="start"
    />
    <ConfirmDialog ref="confirm" title-id="price-approve-title" />
    <RecordCreateDialog
        v-if="working"
        ref="workDialog"
        title-id="price-work-title"
        :definition="working"
        @created="worked"
    />
</template>
