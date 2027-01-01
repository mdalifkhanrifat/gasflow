<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import AppShell from '@/layouts/AppShell.vue';
import {
    periodName,
    periodsUrl,
    type ReadingPeriod,
    settledPeriods,
} from '../../readings/readings';
import { usePricedBuilding } from '../../tariffs/tariffs';
import {
    amountUsed,
    type BillingCycle,
    type BillPreview,
    cyclesUrl,
    type InvoiceLine,
    previewUrl,
} from '../billing';
import BillingIntro from '../BillingIntro.vue';
import UnbilledMeters from '../UnbilledMeters.vue';

// What a month would be billed, before its bills are made (billing.manage).
// The server works out every amount, again when the bills are made.
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const router = useRouter();
const title = computed(() => t('cycle.start'));
const { record } = usePricedBuilding(props.building, title);
const periods = ref<ReadingPeriod[]>([]);
const periodId = ref('');
const preview = ref<BillPreview>();
const cycleId = ref<number | null>(null);
const state = ref<'loading' | 'error' | 'ready'>('loading');
const busy = ref(false);
const refusal = ref('');
let request = 0;

async function loadPreview(): Promise<void> {
    const mine = ++request;
    state.value = 'loading';
    refusal.value = '';
    try {
        const answer = (await readJson(
            previewUrl(props.building, periodId.value),
        )) as { data: BillPreview; meta: { cycle_id: number | null } };
        if (mine === request) {
            preview.value = answer.data;
            cycleId.value = answer.meta.cycle_id;
            state.value = 'ready';
        }
    } catch {
        if (mine === request) {
            state.value = 'error';
        }
    }
}

// The newest month whose readings are approved is shown first.
async function load(): Promise<void> {
    if (periodId.value) {
        return loadPreview();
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
watch(periodId, () => void loadPreview());

const money = (value: string): string =>
    formatMoney(Number(value), locale.value);
// What a back-dated rate adds for earlier bills.
const differenceOn = (lines: readonly InvoiceLine[]): number =>
    lines.reduce(
        (sum, line) => sum + (line.corrects ? Number(line.total) : 0),
        0,
    );
// What its installments add.
const installmentsOn = (lines: readonly InvoiceLine[]): number =>
    lines.reduce(
        (sum, line) => sum + (line.installment ? Number(line.total) : 0),
        0,
    );
const figures = computed(() =>
    preview.value
        ? [
              {
                  label: t('cycle.bills'),
                  value: formatNumber(preview.value.bills.length, locale.value),
              },
              { label: t('invoice.total'), value: money(preview.value.total) },
              {
                  label: t('dashboard.due'),
                  value: preview.value.due_on
                      ? formatDate(preview.value.due_on, locale.value, true)
                      : '–',
              },
          ]
        : [],
);
const columns = computed(() => [
    { label: t('module.flat') },
    { label: t('module.customer') },
    { label: t('meters.number') },
    { label: t('invoice.used'), align: 'end' as const },
    { label: t('dashboard.amount'), align: 'end' as const },
]);

async function make(): Promise<void> {
    if (busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        const answer = (await writeJson(
            cyclesUrl(props.building),
            { reading_period_id: Number(periodId.value) },
            'POST',
        )) as { data: BillingCycle };
        notify(t('cycle.made'));
        await router.push({
            name: 'building-billing-cycle',
            params: { building: props.building, cycle: answer.data.id },
        });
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
    <AppShell :page-label="title">
        <div class="grid min-w-0 gap-4">
            <PageHeading :title="title" :description="t('cycle.start_intro')" />
            <BillingIntro
                :building="building"
                :record="record"
                current="cycles"
            />
            <label
                v-if="periods.length"
                class="flex flex-wrap items-center gap-2 text-sm text-ink"
            >
                {{ t('module.period') }}
                <NativeSelect
                    v-model="periodId"
                    name="period"
                    class="ui-control-compact max-w-full"
                    :disabled="busy"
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

            <StatePanel
                v-if="state === 'loading'"
                state="loading"
                :title="t('cycle.calculating')"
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
                v-else-if="!preview"
                state="empty"
                :title="t('readings.no_period')"
            />
            <StatePanel
                v-else-if="cycleId !== null"
                state="empty"
                :title="t('cycle.exists')"
            >
                <RouterLink
                    :to="{
                        name: 'building-billing-cycle',
                        params: { building, cycle: cycleId },
                    }"
                    class="ui-button"
                >
                    {{ t('cycle.open') }}
                </RouterLink>
            </StatePanel>
            <StatePanel
                v-else-if="preview.blocker"
                state="empty"
                :title="t(`cycle.blocker.${preview.blocker}`)"
            >
                <RouterLink
                    :to="{
                        name:
                            preview.blocker === 'period_not_approved'
                                ? 'building-readings'
                                : 'building-billing-schedule',
                        params: { building },
                    }"
                    class="ui-button"
                >
                    {{
                        t(
                            preview.blocker === 'period_not_approved'
                                ? 'readings.title'
                                : 'tariffs.schedule.title',
                        )
                    }}
                </RouterLink>
            </StatePanel>
            <template v-else>
                <dl class="grid gap-3 sm:grid-cols-3">
                    <StatCard
                        v-for="figure in figures"
                        :key="figure.label"
                        :label="figure.label"
                        :value="figure.value"
                    />
                </dl>
                <div
                    v-if="preview.bills.length"
                    class="flex flex-wrap items-center gap-3"
                >
                    <button
                        type="button"
                        class="ui-button ui-button-primary"
                        :disabled="busy"
                        :aria-busy="busy || undefined"
                        @click="make"
                    >
                        {{ t(busy ? 'cycle.calculating' : 'cycle.make') }}
                    </button>
                    <p class="text-sm text-ink-muted">
                        {{ t('cycle.make_hint') }}
                    </p>
                </div>
                <p v-if="refusal" role="alert" class="text-sm text-danger">
                    {{ refusal }}
                </p>
                <UnbilledMeters :meters="preview.unbilled" />
                <DashboardPanel :title="t('cycle.preview')">
                    <DataTable
                        v-if="preview.bills.length"
                        :label="t('cycle.preview')"
                        :columns="columns"
                        :rows="preview.bills"
                        :row-key="(bill) => `${bill.flat} ${bill.meter_number}`"
                    >
                        <template #default="{ row }">
                            <th scope="row" class="text-start font-semibold">
                                {{ row.flat }}
                            </th>
                            <td>
                                {{ row.customer }}
                                <span
                                    v-if="differenceOn(row.lines)"
                                    class="block text-xs text-ink-muted"
                                    >{{
                                        t('difference.in_bill').replace(
                                            '{amount}',
                                            money(
                                                String(differenceOn(row.lines)),
                                            ),
                                        )
                                    }}</span
                                >
                                <span
                                    v-if="installmentsOn(row.lines)"
                                    class="block text-xs text-ink-muted"
                                    >{{
                                        t('installation.in_bill').replace(
                                            '{amount}',
                                            money(
                                                String(
                                                    installmentsOn(row.lines),
                                                ),
                                            ),
                                        )
                                    }}</span
                                >
                            </td>
                            <td>{{ row.meter_number }}</td>
                            <td class="text-end whitespace-nowrap tabular-nums">
                                {{
                                    amountUsed(
                                        row.consumption,
                                        row.unit,
                                        locale,
                                    )
                                }}
                            </td>
                            <td class="text-end whitespace-nowrap tabular-nums">
                                {{ money(row.total) }}
                            </td>
                        </template>
                    </DataTable>
                    <StatePanel
                        v-else
                        state="empty"
                        :title="t('cycle.nothing')"
                    />
                </DashboardPanel>
            </template>
        </div>
    </AppShell>
</template>
