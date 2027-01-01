<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { ApiValidationError, readJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import AppShell from '@/layouts/AppShell.vue';
import { formatMoney, formatNumber } from '@/lib/format';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { dayRange } from '../billing';
import BillingIntro from '../BillingIntro.vue';
import {
    differencesUrl,
    type PriceDifference,
    settle,
    summary,
    sumOf,
    waiveForm,
} from '../priceDifferences';

// What back-dated rates change on the issued bills of a building
// (billing.view): those nobody decided about, and those that wait for the
// next bill. The vendor's admin applies or waives them (meta.decides).
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const title = computed(() => t('navigation.price_differences'));
const { record } = usePricedBuilding(props.building, title);
const confirm = useTemplateRef('confirm');
const dialog = useTemplateRef('dialog');
const form = ref<RecordCreateDefinition>();
const rows = ref<PriceDifference[]>([]);
const decides = ref(false);
const state = ref<'loading' | 'error' | 'ready'>('loading');
const busy = ref(false);
const refusal = ref('');

async function read(): Promise<void> {
    const answer = (await readJson(differencesUrl(props.building))) as {
        data: PriceDifference[];
        meta: { decides: boolean };
    };
    rows.value = answer.data;
    decides.value = answer.meta.decides;
}

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        await read();
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}
void load();

// The list stays on the page meanwhile.
async function refresh(): Promise<void> {
    try {
        await read();
    } catch {
        notify(t('module.load_failed'), 'danger');
    }
}

const open = computed(() => rows.value.filter(({ id }) => id === null));
const applicable = computed(() =>
    open.value.filter(({ outcome }) => outcome !== 'above_due'),
);
const money = (value: number): string => formatMoney(value, locale.value);
const signed = ({ amount }: PriceDifference): string =>
    `${Number(amount) < 0 ? '−' : '+'}${money(Math.abs(Number(amount)))}`;
const gasOf = (row: PriceDifference): string =>
    t(
        Number(row.charges)
            ? 'difference.gas_and_charges'
            : 'difference.gas_only',
    )
        .replace('{old}', money(Number(row.billed)))
        .replace('{new}', money(Number(row.recalculated)))
        .replace(
            '{charges}',
            `${Number(row.charges) < 0 ? '−' : '+'}${money(Math.abs(Number(row.charges)))}`,
        );
const figures = computed(() => [
    {
        label: t('difference.more'),
        value: money(sumOf(open.value, 1)),
    },
    {
        label: t('difference.less'),
        value: money(sumOf(open.value, -1)),
    },
]);
const groups = computed(() =>
    [
        {
            key: 'open',
            title: t('difference.open'),
            subtitle: t('difference.open_hint'),
            rows: open.value,
        },
        {
            key: 'waiting',
            title: t('difference.waiting'),
            subtitle: t('difference.waiting_hint'),
            rows: rows.value.filter(({ id }) => id !== null),
        },
    ].filter((group) => group.rows.length > 0),
);
const outcomeOf = (row: PriceDifference): string =>
    row.on_invoice
        ? t('difference.on_invoice').replace('{invoice}', row.on_invoice)
        : t(
              row.id !== null && row.outcome === 'tenant_left'
                  ? 'difference.outcome.left_waiting'
                  : `difference.outcome.${row.outcome}`,
          );

async function apply(chosen: readonly PriceDifference[]): Promise<void> {
    if (
        busy.value ||
        !(await confirm.value?.ask({
            title: t('difference.apply'),
            message: `${summary(t, locale.value, chosen)} ${t('difference.apply_hint')}`,
            confirm: t('difference.apply'),
        }))
    ) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        await settle(props.building, chosen, 'apply');
        notify(t('module.saved'));
    } catch (error) {
        refusal.value =
            (error instanceof ApiValidationError && error.firstMessage) ||
            t('module.save_failed');
    }
    // After a refusal too: what was shown may have changed.
    await refresh();
    busy.value = false;
}

async function waive(chosen: readonly PriceDifference[]): Promise<void> {
    refusal.value = '';
    form.value = waiveForm(t, props.building, chosen);
    await nextTick();
    await dialog.value?.open();
}

function waived(): void {
    notify(t('module.saved'));
    void refresh();
}
</script>

<template>
    <AppShell :page-label="title">
        <div class="grid min-w-0 gap-4">
            <PageHeading :title="title" :description="t('difference.intro')" />
            <BillingIntro
                :building="building"
                :record="record"
                current="price_differences"
            />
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
            <template v-else>
                <p v-if="refusal" role="alert" class="text-sm text-danger">
                    {{ refusal }}
                </p>
                <StatePanel
                    v-if="!rows.length"
                    state="empty"
                    :title="t('difference.none')"
                />
                <dl v-if="open.length" class="grid gap-3 sm:grid-cols-2">
                    <StatCard
                        v-for="figure in figures"
                        :key="figure.label"
                        :label="figure.label"
                        :value="figure.value"
                    />
                </dl>
                <div
                    v-if="decides && open.length > 1"
                    class="flex flex-wrap gap-2"
                >
                    <button
                        v-if="applicable.length"
                        type="button"
                        class="ui-button ui-button-primary"
                        :disabled="busy"
                        :aria-busy="busy || undefined"
                        @click="apply(applicable)"
                    >
                        {{ t('difference.apply_all') }}
                    </button>
                    <button
                        type="button"
                        class="ui-button"
                        :disabled="busy"
                        @click="waive(open)"
                    >
                        {{ t('difference.waive_all') }}
                    </button>
                </div>
                <DashboardPanel
                    v-for="group in groups"
                    :key="group.key"
                    :title="`${group.title} (${formatNumber(group.rows.length, locale)})`"
                    :subtitle="group.subtitle"
                >
                    <ul class="divide-y divide-line border-t border-line">
                        <li
                            v-for="row in group.rows"
                            :key="`${row.line_id}-${row.id}`"
                            class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm wrap-anywhere"
                        >
                            <div class="grid min-w-0 gap-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold tabular-nums">{{
                                        signed(row)
                                    }}</span>
                                    <RouterLink
                                        :to="{
                                            name: 'building-invoice',
                                            params: {
                                                building,
                                                invoice: row.invoice.id,
                                            },
                                        }"
                                        class="ui-record-link"
                                        >{{ row.invoice.flat }} ·
                                        {{ row.invoice.customer }}</RouterLink
                                    >
                                </div>
                                <p class="text-ink-muted">
                                    {{
                                        dayRange(
                                            row.starts_on,
                                            row.ends_on,
                                            locale,
                                        )
                                    }}
                                    ·
                                    {{ gasOf(row) }}
                                </p>
                                <p>{{ outcomeOf(row) }}</p>
                            </div>
                            <div
                                v-if="decides && !row.on_invoice"
                                class="flex flex-wrap gap-2"
                            >
                                <button
                                    v-if="
                                        row.id === null &&
                                        row.outcome !== 'above_due'
                                    "
                                    type="button"
                                    class="ui-button"
                                    :disabled="busy"
                                    @click="apply([row])"
                                >
                                    {{ t('difference.apply') }}
                                </button>
                                <button
                                    type="button"
                                    class="ui-button"
                                    :disabled="busy"
                                    @click="waive([row])"
                                >
                                    {{ t('difference.waive') }}
                                </button>
                            </div>
                        </li>
                    </ul>
                </DashboardPanel>
            </template>
        </div>
        <ConfirmDialog ref="confirm" title-id="apply-differences-title" />
        <RecordCreateDialog
            v-if="form"
            ref="dialog"
            title-id="waive-differences-title"
            :definition="form"
            @created="waived"
        />
    </AppShell>
</template>
