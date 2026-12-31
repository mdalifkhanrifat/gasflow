<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useAuth } from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import type { SupplyReceipt, SupplyWork } from './supply';

// One gas supply receipt: what was bought, and the next step. Recording and
// verifying happen here; for the other work the page opens a form.
const props = defineProps<{ url: string; manages: boolean }>();
const emit = defineEmits<{
    work: [work: 'edit' | 'cancel', receipt: SupplyReceipt];
    changed: [];
}>();
const { t, locale } = useLocale();
const { can } = useCan();
const { currentUser } = useAuth();
const dialog = useTemplateRef('dialog');
const receipt = ref<SupplyReceipt>();
const busy = ref(false);
// Shown in the sheet: a toast would lie behind it.
const refusal = ref('');

const facts = computed(() => {
    const item = receipt.value;
    if (!item) {
        return [];
    }
    return [
        [t('supply.date'), formatDate(item.supply_date, locale.value, true)],
        [t('supply.supplier'), item.supplier_name],
        [t('supply.reference'), item.supplier_reference],
        [
            t('supply.quantity'),
            formatNumber(Number(item.quantity), locale.value),
        ],
        [
            t('supply.unit_cost'),
            item.unit_cost &&
                formatNumber(Number(item.unit_cost), locale.value, 4),
        ],
        [
            t('supply.total_cost'),
            item.total_cost &&
                formatMoney(Number(item.total_cost), locale.value),
        ],
        [t('supply.recorded_by'), recorder.value],
        [t('meters.note'), item.notes],
    ].flatMap(([label, value]) => (label && value ? [{ label, value }] : []));
});

const recorder = computed(() =>
    receipt.value && ['recorded', 'verified'].includes(receipt.value.status)
        ? (receipt.value.recorded_by?.name ?? t('readings.someone'))
        : null,
);

const verifies = computed(
    () => receipt.value?.status === 'recorded' && can('gas_supply.verify'),
);
const own = computed(
    () => receipt.value?.recorded_by?.id === currentUser.value?.user.id,
);

const works = computed<SupplyWork[]>(() => {
    if (!props.manages) {
        return [];
    }
    if (receipt.value?.status === 'draft') {
        return ['record', 'edit', 'cancel'];
    }
    return [
        ...(verifies.value && !own.value ? ['verify' as const] : []),
        ...(receipt.value?.status === 'recorded' && can('gas_supply.cancel')
            ? ['cancel' as const]
            : []),
    ];
});

function open(item: SupplyReceipt): void {
    receipt.value = item;
    refusal.value = '';
    dialog.value?.open();
}

async function moveTo(status: 'recorded' | 'verified'): Promise<void> {
    const shown = receipt.value;
    if (!shown || busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        const answer = (await writeJson(`${props.url}/${shown.id}/status`, {
            status,
        })) as { data: SupplyReceipt };
        // Another receipt may have been opened meanwhile.
        if (receipt.value?.id === shown.id) {
            receipt.value = answer.data;
        }
        emit('changed');
    } catch (error) {
        if (receipt.value?.id === shown.id) {
            refusal.value =
                (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed');
        }
    } finally {
        busy.value = false;
    }
}

function start(work: SupplyWork): void {
    if (work === 'record') {
        void moveTo('recorded');
    } else if (work === 'verify') {
        void moveTo('verified');
    } else if (receipt.value) {
        dialog.value?.close();
        emit('work', work, receipt.value);
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="supply-sheet-title"
        layout="sheet"
        :title="receipt?.supply_no ?? t('supply.title')"
        :description="t('supply.sheet_description')"
    >
        <div v-if="receipt" class="grid gap-5">
            <StatusBadge
                entity="gas_supply_receipts"
                :value="receipt.status"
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
            <p
                v-if="manages && receipt.status === 'draft'"
                class="text-sm text-ink-muted"
            >
                {{ t('supply.draft_hint') }}
            </p>
            <p v-if="manages && verifies && own" class="text-sm text-ink-muted">
                {{ t('supply.own_receipt') }}
            </p>
            <div v-if="works.length" class="flex flex-wrap gap-2">
                <button
                    v-for="work in works"
                    :key="work"
                    type="button"
                    class="ui-button"
                    :class="{
                        'ui-button-primary': ['record', 'verify'].includes(
                            work,
                        ),
                    }"
                    :disabled="busy"
                    @click="start(work)"
                >
                    {{ t(`supply.work.${work}`) }}
                </button>
            </div>
            <p v-if="refusal" role="alert" class="text-sm text-danger">
                {{ refusal }}
            </p>
        </div>
    </FormDialog>
</template>
