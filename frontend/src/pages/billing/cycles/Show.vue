<script setup lang="ts">
import { Printer } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatMonth,
    formatNumber,
} from '@/lib/format';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import {
    type BillingCycle,
    type BillPreview,
    cyclesUrl,
    dayRange,
    type Invoice,
    previewUrl,
    type Unbilled,
} from '../billing';
import BillingIntro from '../BillingIntro.vue';
import { invoiceColumns } from '../invoices/columns';
import UnbilledMeters from '../UnbilledMeters.vue';

// The bills of one month, and its steps: calculated again while in review
// (meta.manages), approved, issued, locked, sent back or cancelled
// (meta.decides). The bills move with their month.
const props = defineProps<{ building: string; cycle: string }>();
type Step = 'calculate' | 'approved' | 'issued' | 'locked';
type Undo = 'review' | 'cancelled';
const { t, locale } = useLocale();
const { notify } = useToast();
const listing = useTemplateRef('listing');
const confirm = useTemplateRef('confirm');
const reasonDialog = useTemplateRef('reasonDialog');
const reasonForm = ref<RecordCreateDefinition>();
const url = `${cyclesUrl(props.building)}/${props.cycle}`;
const shown = ref<BillingCycle>();
const manages = ref(false);
const decides = ref(false);
const unbilled = ref<Unbilled[]>([]);
const working = ref<Step>();
const refusal = ref('');

const title = computed(() =>
    shown.value
        ? t('cycle.of').replace(
              '{month}',
              formatMonth(
                  `${shown.value.year}-${String(shown.value.month).padStart(2, '0')}`,
                  locale.value,
              ),
          )
        : t('navigation.cycles'),
);
const { record } = usePricedBuilding(props.building, title);
const source = serverTableSource(`${url}/invoices`, (item) => item as Invoice);
const columns = computed(() => invoiceColumns(t));

// Who gets no bill matters until the month is approved.
async function loadUnbilled(cycle: BillingCycle): Promise<void> {
    if (!manages.value || cycle.status !== 'review') {
        unbilled.value = [];
        return;
    }
    try {
        const answer = (await readJson(
            previewUrl(props.building, cycle.reading_period_id),
        )) as { data: BillPreview };
        if (shown.value === cycle) {
            unbilled.value = answer.data.unbilled;
        }
    } catch {
        // The bills themselves are shown without it.
    }
}

async function load(): Promise<void> {
    try {
        const answer = (await readJson(url)) as {
            data: BillingCycle;
            meta: { manages: boolean; decides: boolean };
        };
        manages.value = answer.meta.manages;
        decides.value = answer.meta.decides;
        shown.value = answer.data;
        if (shown.value) {
            void loadUnbilled(shown.value);
        }
    } catch {
        // The list below says that the month cannot be opened.
    }
}
void load();

const figures = computed(() =>
    shown.value
        ? [
              {
                  label: t('cycle.bills'),
                  value: formatNumber(shown.value.invoices, locale.value),
              },
              {
                  label: t('invoice.total'),
                  value: formatMoney(Number(shown.value.total), locale.value),
              },
              {
                  label: t('dashboard.due'),
                  value: formatDate(shown.value.due_on, locale.value, true),
              },
          ]
        : [],
);

const steps = computed<Step[]>(() => {
    const next: Record<string, Step | undefined> = {
        review: 'approved',
        approved: 'issued',
        issued: 'locked',
    };
    const step = next[shown.value?.status ?? ''];
    return [
        ...(decides.value && step ? [step] : []),
        ...(manages.value && shown.value?.status === 'review'
            ? ['calculate' as const]
            : []),
    ];
});
const undo = computed<Undo | undefined>(() =>
    !decides.value
        ? undefined
        : shown.value?.status === 'review'
          ? 'cancelled'
          : shown.value?.status === 'approved'
            ? 'review'
            : undefined,
);
const hint = computed(() => {
    const status = shown.value?.status;
    if (status === 'review' && manages.value) {
        return t(decides.value ? 'cycle.hint.review' : 'cycle.hint.waiting');
    }
    return (status === 'approved' || status === 'issued') && decides.value
        ? t(`cycle.hint.${status}`)
        : '';
});

async function changed(message = t('module.saved')): Promise<void> {
    notify(message);
    await Promise.all([load(), listing.value?.reload()]);
}

async function take(step: Step): Promise<void> {
    if (working.value) {
        return;
    }
    if (
        (step === 'issued' || step === 'locked') &&
        !(await confirm.value?.ask({
            title: t(`cycle.step.${step}`),
            message: t(`cycle.confirm.${step}`),
            confirm: t(`cycle.step.${step}`),
        }))
    ) {
        return;
    }
    working.value = step;
    refusal.value = '';
    try {
        await (step === 'calculate'
            ? writeJson(`${url}/calculation`, {})
            : writeJson(`${url}/status`, { status: step }));
        await changed();
    } catch (error) {
        refusal.value =
            (error instanceof ApiValidationError && error.firstMessage) ||
            t('module.save_failed');
    } finally {
        working.value = undefined;
    }
}

async function takeBack(status: Undo): Promise<void> {
    refusal.value = '';
    reasonForm.value = {
        label: t(`cycle.step.${status}`),
        description: t(`cycle.confirm.${status}`),
        fields: [{ name: 'reason', label: t('meters.reason') }],
        save: async (values) => {
            await writeJson(`${url}/status`, { ...values, status });
        },
    };
    await nextTick();
    await reasonDialog.value?.open();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="bills.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :row-link="
            (row) => ({
                name: 'building-invoice',
                params: { building, invoice: row.id },
            })
        "
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="cycles"
            />
            <template v-if="shown">
                <div
                    class="flex flex-wrap items-center gap-2 text-sm text-ink-muted"
                >
                    <StatusBadge
                        entity="billing_cycles"
                        :value="shown.status"
                    />
                    <span>{{
                        dayRange(shown.starts_on, shown.ends_on, locale)
                    }}</span>
                    <span v-if="shown.calculated_at">{{
                        t('cycle.calculated_at').replace(
                            '{time}',
                            formatDateTime(shown.calculated_at, locale),
                        )
                    }}</span>
                </div>
                <dl class="grid gap-3 sm:grid-cols-3">
                    <StatCard
                        v-for="figure in figures"
                        :key="figure.label"
                        :label="figure.label"
                        :value="figure.value"
                    />
                </dl>
                <p v-if="hint" class="text-sm text-ink">{{ hint }}</p>
                <RouterLink
                    v-if="['issued', 'locked'].includes(shown.status)"
                    :to="{
                        name: 'building-billing-cycle-print',
                        params: { building, cycle },
                    }"
                    class="ui-button justify-self-start"
                >
                    <Printer />
                    {{ t('print_month.title') }}
                </RouterLink>
                <div
                    v-if="steps.length || undo"
                    class="flex flex-wrap items-center gap-2"
                >
                    <button
                        v-for="(step, index) in steps"
                        :key="step"
                        type="button"
                        class="ui-button"
                        :class="{
                            'ui-button-primary':
                                index === 0 && step !== 'calculate',
                        }"
                        :disabled="!!working"
                        :aria-busy="working === step || undefined"
                        @click="take(step)"
                    >
                        {{
                            t(
                                working === 'calculate' && step === 'calculate'
                                    ? 'cycle.calculating'
                                    : `cycle.step.${step}`,
                            )
                        }}
                    </button>
                    <button
                        v-if="undo"
                        type="button"
                        class="ui-button"
                        :disabled="!!working"
                        @click="takeBack(undo)"
                    >
                        {{ t(`cycle.step.${undo}`) }}
                    </button>
                </div>
                <p v-if="refusal" role="alert" class="text-sm text-danger">
                    {{ refusal }}
                </p>
                <UnbilledMeters :meters="unbilled" />
            </template>
        </template>
    </ModuleListing>
    <ConfirmDialog ref="confirm" title-id="cycle-confirm-title" />
    <RecordCreateDialog
        v-if="reasonForm"
        ref="reasonDialog"
        title-id="cycle-reason-title"
        :definition="reasonForm"
        @created="changed()"
    />
</template>
