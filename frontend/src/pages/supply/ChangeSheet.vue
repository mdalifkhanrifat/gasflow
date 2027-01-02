<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatNumber } from '@/lib/format';
import type { SupplyChange } from './changes';

// One change of gas: the day, the vendor and the readings, and the next step.
// It is verified here; the page opens the form that cancels it.
const props = defineProps<{ url: string; decides: boolean }>();
const emit = defineEmits<{ cancel: [change: SupplyChange]; changed: [] }>();
const { t, locale } = useLocale();
const dialog = useTemplateRef('dialog');
const change = ref<SupplyChange>();
const busy = ref(false);
// Shown in the sheet: a toast would lie behind it.
const refusal = ref('');

const facts = computed(() => {
    const item = change.value;
    if (!item) {
        return [];
    }
    return [
        [
            t('supply_change.day'),
            formatDate(item.effective_on, locale.value, true),
        ],
        [t('meters.reason'), t(`supply_change.reason.${item.reason}`)],
        [t('supply_change.supplier'), item.supplier_name],
        [t('ownership.vendor'), item.vendor.name],
        ...item.readings.map((taken) => [
            t('supply_change.reading_of').replace(
                '{meter}',
                taken.meter_number,
            ),
            formatNumber(Number(taken.reading), locale.value, 3),
        ]),
        [
            t('supply.recorded_by'),
            item.recorded_by?.name ?? t('readings.someone'),
        ],
        [t('supply_change.verified_by'), item.verified_by?.name],
        [t('meters.note'), item.notes],
    ].flatMap(([label, value]) => (label && value ? [{ label, value }] : []));
});

function open(item: SupplyChange): void {
    change.value = item;
    refusal.value = '';
    dialog.value?.open();
}

async function verify(): Promise<void> {
    const shown = change.value;
    if (!shown || busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        const answer = (await writeJson(`${props.url}/${shown.id}/status`, {
            status: 'verified',
        })) as { data: SupplyChange };
        // Another change may have been opened meanwhile.
        if (change.value?.id === shown.id) {
            change.value = answer.data;
        }
        emit('changed');
    } catch (error) {
        if (change.value?.id === shown.id) {
            refusal.value =
                (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed');
        }
    } finally {
        busy.value = false;
    }
}

function cancel(): void {
    if (change.value) {
        dialog.value?.close();
        emit('cancel', change.value);
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="supply-change-title"
        layout="sheet"
        :title="t('supply_change.title')"
        :description="t('supply_change.sheet_description')"
    >
        <div v-if="change" class="grid gap-5">
            <StatusBadge
                entity="supply_changes"
                :value="change.status"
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
                v-if="change.status === 'recorded'"
                class="text-sm text-ink-muted"
            >
                {{ t('supply_change.recorded_hint') }}
            </p>
            <div
                v-if="decides && change.status !== 'cancelled'"
                class="flex flex-wrap gap-2"
            >
                <button
                    v-if="change.status === 'recorded'"
                    type="button"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                    @click="verify"
                >
                    {{ t('supply.work.verify') }}
                </button>
                <button
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="cancel"
                >
                    {{ t('supply_change.cancel') }}
                </button>
            </div>
            <p v-if="refusal" role="alert" class="text-sm text-danger">
                {{ refusal }}
            </p>
        </div>
    </FormDialog>
</template>
