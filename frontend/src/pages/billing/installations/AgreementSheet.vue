<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import {
    type Agreement,
    agreementsUrl,
    type Installment,
    owedDirectly,
    partsOf,
    type ReasonedMove,
} from './installations';

// One agreement with its parts and the bills they are on. It is started here;
// the page opens the forms that change it or ask for a reason.
const props = defineProps<{
    building: string;
    manages: boolean;
    decides: boolean;
    receives: boolean;
}>();
const emit = defineEmits<{
    changed: [];
    edit: [agreement: Agreement];
    pay: [agreement: Agreement];
    move: [agreement: Agreement, status: ReasonedMove];
    waive: [agreement: Agreement, part: Installment];
}>();
const { t, locale } = useLocale();
const dialog = useTemplateRef('dialog');
const agreement = ref<Agreement>();
const unread = ref(false);
const busy = ref(false);
// Shown in the sheet: a toast would lie behind it.
const refusal = ref('');

const money = (value: string | number): string =>
    formatMoney(Number(value), locale.value);
const day = (value: string): string => formatDate(value, locale.value, true);
const count = (value: number): string => formatNumber(value, locale.value);

const monthly = computed(() => {
    const item = agreement.value;
    if (!item) {
        return '';
    }
    const { each, last } = partsOf(
        item.principal_amount,
        item.installment_count,
    );
    return t(
        each === last ? 'installation.parts' : 'installation.parts_and_last',
    )
        .replace('{count}', count(item.installment_count))
        .replace('{amount}', money(each))
        .replace('{last}', money(last));
});

const facts = computed(() => {
    const item = agreement.value;
    if (!item) {
        return [];
    }
    const started = item.status !== 'draft';
    return [
        [t('module.customer'), item.customer],
        [t('module.flat'), item.flat.code],
        [t('ownership.vendor'), item.vendor],
        [t('installation.amount'), money(item.principal_amount)],
        [t('installation.monthly'), monthly.value],
        [t('installation.start'), day(item.start_date)],
        [t('installation.billed'), started && money(item.billed_amount)],
        [t('installation.scheduled'), started && money(item.scheduled_amount)],
        [
            t('installation.direct'),
            Number(item.direct_amount) > 0 && money(item.direct_amount),
        ],
        [
            t('installation.waived'),
            Number(item.waived_amount) > 0 && money(item.waived_amount),
        ],
        [t('correction.written'), item.created_by?.name],
        [t('credit.approved'), item.approved_by?.name],
        [t('installation.description'), item.description],
    ].flatMap(([label, value]) => (label && value ? [{ label, value }] : []));
});

const hint = computed(() => {
    switch (agreement.value?.status) {
        case 'draft':
            return t(
                props.decides
                    ? 'installation.start_note'
                    : 'installation.draft_note',
            );
        case 'defaulted':
            return t('installation.defaulted_note');
        default:
            return '';
    }
});

const moves = computed<ReasonedMove[]>(() => {
    if (!props.decides) {
        return [];
    }
    switch (agreement.value?.status) {
        case 'draft':
            return ['cancelled'];
        case 'active':
            return ['defaulted', 'cancelled'];
        case 'defaulted':
            return ['active', 'cancelled'];
        default:
            return [];
    }
});

const owed = computed(() =>
    agreement.value ? owedDirectly(agreement.value) : 0,
);

const waivable = (part: Installment): boolean =>
    props.decides && part.status === 'scheduled' && !part.invoice;

async function load(id: number): Promise<void> {
    unread.value = false;
    try {
        const answer = (await readJson(
            `${agreementsUrl(props.building)}/${id}`,
        )) as { data: Agreement };
        // Another one may have been opened meanwhile.
        if (agreement.value?.id === id) {
            agreement.value = answer.data;
        }
    } catch {
        if (agreement.value?.id === id) {
            unread.value = true;
        }
    }
}

function open(item: Agreement): void {
    agreement.value = item;
    refusal.value = '';
    dialog.value?.open();
    void load(item.id);
}

async function start(): Promise<void> {
    const shown = agreement.value;
    if (!shown || busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        const answer = (await writeJson(
            `${agreementsUrl(props.building)}/${shown.id}/status`,
            { status: 'active' },
        )) as { data: Agreement };
        if (agreement.value?.id === shown.id) {
            agreement.value = answer.data;
        }
        emit('changed');
    } catch (error) {
        if (agreement.value?.id === shown.id) {
            refusal.value =
                (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed');
        }
    } finally {
        busy.value = false;
    }
}

// The form takes the sheet's place.
function hand(send: (item: Agreement) => void): void {
    if (agreement.value) {
        dialog.value?.close();
        send(agreement.value);
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="installation-title"
        layout="sheet"
        :title="agreement?.agreement_no ?? ''"
        :description="t('installation.sheet_description')"
    >
        <div v-if="agreement" class="grid gap-5">
            <StatusBadge
                entity="installation_agreements"
                :value="agreement.status"
                class="w-fit"
            />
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
            <p v-if="hint" class="text-sm text-ink-muted">{{ hint }}</p>
            <div
                v-if="(manages && agreement.status === 'draft') || moves.length"
                class="flex flex-wrap gap-2"
            >
                <button
                    v-if="decides && agreement.status === 'draft'"
                    type="button"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                    @click="start"
                >
                    {{ t('installation.work.start') }}
                </button>
                <button
                    v-if="manages && agreement.status === 'draft'"
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="hand((item) => emit('edit', item))"
                >
                    {{ t('module.edit') }}
                </button>
                <button
                    v-for="status in moves"
                    :key="status"
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="hand((item) => emit('move', item, status))"
                >
                    {{
                        t(
                            `installation.work.${status === 'active' ? 'resume' : status}`,
                        )
                    }}
                </button>
            </div>
            <div v-if="owed > 0" class="grid gap-2">
                <p class="text-sm text-ink">
                    {{
                        t('installation.owed_note').replace(
                            '{amount}',
                            money(owed),
                        )
                    }}
                </p>
                <button
                    v-if="receives"
                    type="button"
                    class="ui-button ui-button-primary w-fit"
                    :disabled="busy"
                    @click="hand((item) => emit('pay', item))"
                >
                    {{ t('payment.add') }}
                </button>
            </div>
            <p v-if="refusal" role="alert" class="text-sm text-danger">
                {{ refusal }}
            </p>
            <p v-if="unread" role="alert" class="text-sm text-danger">
                {{ t('installation.unread') }}
            </p>
            <section v-if="agreement.installments?.length">
                <h3 class="mb-2 text-field-output font-semibold text-ink">
                    {{ t('installation.installments') }}
                </h3>
                <ul
                    class="divide-y divide-line rounded-panel border border-line"
                >
                    <li
                        v-for="part in agreement.installments"
                        :key="part.id"
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                    >
                        <div class="grid min-w-0 gap-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold tabular-nums"
                                    >{{ count(part.no) }}.
                                    {{ money(part.amount) }}</span
                                >
                                <StatusBadge
                                    entity="installation_installments"
                                    :value="part.status"
                                />
                            </div>
                            <span class="wrap-anywhere text-ink-muted">
                                {{ day(part.due_on) }}
                                <template
                                    v-if="part.status === 'partially_paid'"
                                >
                                    · {{ t('account.paid') }}
                                    {{ money(part.paid) }}
                                </template>
                                <template v-if="part.invoice">
                                    ·
                                    <RouterLink
                                        :to="{
                                            name: 'building-invoice',
                                            params: {
                                                building,
                                                invoice: part.invoice.id,
                                            },
                                        }"
                                        class="underline"
                                        >{{
                                            part.invoice.invoice_no
                                        }}</RouterLink
                                    >
                                </template>
                            </span>
                        </div>
                        <button
                            v-if="waivable(part)"
                            type="button"
                            class="ui-button"
                            :disabled="busy"
                            :aria-label="`${t('installation.work.waive')}: ${count(part.no)}`"
                            @click="hand((item) => emit('waive', item, part))"
                        >
                            {{ t('installation.work.waive') }}
                        </button>
                    </li>
                </ul>
            </section>
        </div>
    </FormDialog>
</template>
