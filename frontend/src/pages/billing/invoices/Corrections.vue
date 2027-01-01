<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDateTime, formatMoney } from '@/lib/format';
import type { CreditNote, Dispute, Invoice } from '../billing';
import {
    answerForm,
    creditForm,
    creditNotesUrl,
    disputeForm,
    disputesUrl,
    takeCreditBackForm,
} from '../corrections';

// What happened to an issued bill afterwards: its credit notes and the
// customer's disputes, with the steps the user may take (manages writes
// them, decides decides the credit notes). Not printed.
const props = defineProps<{
    building: string;
    invoice: Invoice;
    manages: boolean;
    decides: boolean;
}>();
const emit = defineEmits<{ changed: [] }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const dialog = useTemplateRef('dialog');
const form = ref<RecordCreateDefinition>();
const busy = ref(false);
const refusal = ref('');

const notes = computed(() => props.invoice.credit_notes ?? []);
const disputes = computed(() => props.invoice.disputes ?? []);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value, props.invoice.currency);
// What other credit notes left of it, paid or not.
const most = computed(
    () => Number(props.invoice.due ?? 0) + Number(props.invoice.paid ?? 0),
);
const creditable = computed(
    () =>
        props.manages &&
        props.invoice.status !== 'written_off' &&
        most.value > 0,
);
const isOpen = (dispute: Dispute): boolean =>
    ['open', 'investigating'].includes(dispute.status);
const disputable = computed(
    () => props.manages && !disputes.value.some(isOpen),
);

// "Rahim · 1 Jan 2027, 9:30 am"; the name only for who may see it.
const written = (by: { name: string } | null, at: string): string =>
    [by?.name, formatDateTime(at, locale.value)].filter(Boolean).join(' · ');

async function open(next: RecordCreateDefinition): Promise<void> {
    refusal.value = '';
    form.value = next;
    await nextTick();
    await dialog.value?.open();
}

function changed(): void {
    notify(t('module.saved'));
    emit('changed');
}

async function move(url: string, status: string): Promise<void> {
    if (busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        await writeJson(`${url}/status`, { status });
        changed();
    } catch (error) {
        refusal.value =
            (error instanceof ApiValidationError && error.firstMessage) ||
            t('module.save_failed');
    } finally {
        busy.value = false;
    }
}

const approve = (note: CreditNote): Promise<void> =>
    move(`${creditNotesUrl(props.building)}/${note.id}`, 'approved');
const investigate = (dispute: Dispute): Promise<void> =>
    move(`${disputesUrl(props.building)}/${dispute.id}`, 'investigating');
</script>

<template>
    <div class="grid gap-4 print:hidden">
        <p v-if="refusal" role="alert" class="text-sm text-danger">
            {{ refusal }}
        </p>
        <DashboardPanel
            :title="t('navigation.credit_notes')"
            :subtitle="t('credit.intro')"
        >
            <template v-if="creditable" #action>
                <button
                    type="button"
                    class="ui-button"
                    @click="
                        open(
                            creditForm(
                                t,
                                building,
                                invoice.id,
                                money(String(most)),
                            ),
                        )
                    "
                >
                    {{ t('credit.add') }}
                </button>
            </template>
            <p v-if="!notes.length" class="px-4 pb-4 text-sm text-ink-muted">
                {{ t('credit.none') }}
            </p>
            <ul v-else class="divide-y divide-line border-t border-line">
                <li
                    v-for="note in notes"
                    :key="note.id"
                    class="grid gap-1.5 px-4 py-3 text-sm wrap-anywhere"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold tabular-nums">{{
                            money(note.amount)
                        }}</span>
                        <StatusBadge
                            entity="credit_notes"
                            :value="note.status"
                            compact
                        />
                        <span class="text-ink-muted">{{
                            note.credit_note_no
                        }}</span>
                    </div>
                    <p>{{ note.reason }}</p>
                    <p class="text-xs text-ink-muted">
                        {{ t('correction.written') }}
                        {{ written(note.created_by, note.created_at) }}
                    </p>
                    <p v-if="note.approved_at" class="text-xs text-ink-muted">
                        {{ t('credit.approved') }}
                        {{ written(note.approved_by, note.approved_at) }}
                    </p>
                    <div
                        v-if="
                            decides &&
                            ['pending_approval', 'approved'].includes(
                                note.status,
                            )
                        "
                        class="mt-1 flex flex-wrap gap-2"
                    >
                        <template v-if="note.status === 'pending_approval'">
                            <button
                                type="button"
                                class="ui-button ui-button-primary"
                                :disabled="busy"
                                @click="approve(note)"
                            >
                                {{ t('credit.step.approved') }}
                            </button>
                            <button
                                type="button"
                                class="ui-button"
                                :disabled="busy"
                                @click="
                                    open(
                                        takeCreditBackForm(
                                            t,
                                            building,
                                            note,
                                            'rejected',
                                        ),
                                    )
                                "
                            >
                                {{ t('credit.step.rejected') }}
                            </button>
                        </template>
                        <button
                            v-else
                            type="button"
                            class="ui-button"
                            :disabled="busy"
                            @click="
                                open(
                                    takeCreditBackForm(
                                        t,
                                        building,
                                        note,
                                        'void',
                                    ),
                                )
                            "
                        >
                            {{ t('credit.step.void') }}
                        </button>
                    </div>
                    <p
                        v-else-if="
                            manages && note.status === 'pending_approval'
                        "
                        class="text-xs text-ink-muted"
                    >
                        {{ t('credit.waiting') }}
                    </p>
                </li>
            </ul>
        </DashboardPanel>

        <DashboardPanel
            :title="t('navigation.objections')"
            :subtitle="t('dispute.intro')"
        >
            <template v-if="disputable" #action>
                <button
                    type="button"
                    class="ui-button"
                    @click="open(disputeForm(t, building, invoice.id))"
                >
                    {{ t('dispute.add') }}
                </button>
            </template>
            <p v-if="!disputes.length" class="px-4 pb-4 text-sm text-ink-muted">
                {{ t('dispute.none') }}
            </p>
            <ul v-else class="divide-y divide-line border-t border-line">
                <li
                    v-for="dispute in disputes"
                    :key="dispute.id"
                    class="grid gap-1.5 px-4 py-3 text-sm wrap-anywhere"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold">{{
                            t(`dispute.category.${dispute.category}`)
                        }}</span>
                        <StatusBadge
                            entity="billing_disputes"
                            :value="dispute.status"
                            compact
                        />
                        <span class="text-ink-muted">{{
                            dispute.dispute_no
                        }}</span>
                    </div>
                    <p class="whitespace-pre-line">{{ dispute.description }}</p>
                    <p class="text-xs text-ink-muted">
                        {{ t('correction.written') }}
                        {{ written(dispute.created_by, dispute.created_at) }}
                    </p>
                    <template v-if="dispute.resolution">
                        <p class="whitespace-pre-line">
                            <span class="font-semibold"
                                >{{ t('dispute.resolution') }}:</span
                            >
                            {{ dispute.resolution }}
                        </p>
                        <p
                            v-if="dispute.resolved_at"
                            class="text-xs text-ink-muted"
                        >
                            {{ formatDateTime(dispute.resolved_at, locale) }}
                        </p>
                    </template>
                    <div
                        v-if="manages && isOpen(dispute)"
                        class="mt-1 flex flex-wrap gap-2"
                    >
                        <button
                            v-if="dispute.status === 'open'"
                            type="button"
                            class="ui-button"
                            :disabled="busy"
                            @click="investigate(dispute)"
                        >
                            {{ t('dispute.step.investigating') }}
                        </button>
                        <button
                            v-for="status in [
                                'resolved' as const,
                                'rejected' as const,
                                'closed' as const,
                            ]"
                            :key="status"
                            type="button"
                            class="ui-button"
                            :disabled="busy"
                            @click="
                                open(answerForm(t, building, dispute, status))
                            "
                        >
                            {{ t(`dispute.step.${status}`) }}
                        </button>
                    </div>
                </li>
            </ul>
        </DashboardPanel>
        <RecordCreateDialog
            v-if="form"
            ref="dialog"
            title-id="invoice-correction-title"
            :definition="form"
            @created="changed"
        />
    </div>
</template>
