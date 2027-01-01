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
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { dayIn } from '../../meters/meters';
import { textIn } from '../../plans/plans';
import {
    giveRefundForm,
    type Payment,
    paymentsUrl,
    type Refund,
    refundForm,
    refundsUrl,
    rejectRefundForm,
    usePaymentMethods,
} from './payments';

// What happens to the advance of a payment: put on bills or given back. Who
// records money asks for it (manages), an administrator decides and says how
// it was given (decides). Not printed.
const props = defineProps<{
    building: string;
    payment: Payment;
    manages: boolean;
    decides: boolean;
    timezone: string;
}>();
const emit = defineEmits<{ changed: [] }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const { methods, methodName } = usePaymentMethods();
const dialog = useTemplateRef('dialog');
const form = ref<RecordCreateDefinition>();
const busy = ref(false);
const refusal = ref('');

const refunds = computed(() => props.payment.refunds ?? []);
const left = computed(() => Number(props.payment.unallocated) > 0);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value, props.payment.currency);
const written = (by: { name: string } | null, at: string): string =>
    [by?.name, formatDateTime(at, locale.value)].filter(Boolean).join(' · ');
const given = (refund: Refund): string =>
    [
        refund.given_at &&
            formatDate(
                dayIn(props.timezone, refund.given_at),
                locale.value,
                true,
            ),
        refund.method && methodName(refund.method),
        refund.reference,
    ]
        .filter(Boolean)
        .join(' · ');

async function open(next: RecordCreateDefinition): Promise<void> {
    refusal.value = '';
    form.value = next;
    await nextTick();
    await dialog.value?.open();
}

const give = (refund: Refund): Promise<void> =>
    open(
        giveRefundForm(
            t,
            props.building,
            refund,
            dayIn(props.timezone),
            methods.value.map(({ code, name }) => ({
                value: code,
                label: textIn(name, locale.value),
            })),
        ),
    );

function changed(): void {
    notify(t('module.saved'));
    emit('changed');
}

async function send(
    url: string,
    data: object,
    method: 'POST' | 'PUT',
): Promise<void> {
    if (busy.value) {
        return;
    }
    busy.value = true;
    refusal.value = '';
    try {
        await writeJson(url, data, method);
        changed();
    } catch (error) {
        refusal.value =
            (error instanceof ApiValidationError && error.firstMessage) ||
            t('module.save_failed');
    } finally {
        busy.value = false;
    }
}

const useAdvance = (): Promise<void> =>
    send(
        `${paymentsUrl(props.building)}/${props.payment.id}/allocations`,
        {},
        'POST',
    );
const approve = (refund: Refund): Promise<void> =>
    send(
        `${refundsUrl(props.building)}/${refund.id}/status`,
        { status: 'approved' },
        'PUT',
    );
</script>

<template>
    <div v-if="left || refunds.length" class="grid gap-4 print:hidden">
        <p v-if="refusal" role="alert" class="text-sm text-danger">
            {{ refusal }}
        </p>
        <DashboardPanel
            :title="t('refund.title')"
            :subtitle="
                left
                    ? t('refund.left').replace(
                          '{amount}',
                          money(payment.unallocated),
                      )
                    : undefined
            "
        >
            <template v-if="manages && left" #action>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        class="ui-button"
                        :disabled="busy"
                        @click="useAdvance"
                    >
                        {{ t('refund.use') }}
                    </button>
                    <button
                        type="button"
                        class="ui-button"
                        @click="
                            open(
                                refundForm(
                                    t,
                                    building,
                                    payment,
                                    money(payment.unallocated),
                                ),
                            )
                        "
                    >
                        {{ t('refund.ask') }}
                    </button>
                </div>
            </template>
            <p v-if="!refunds.length" class="px-4 pb-4 text-sm text-ink-muted">
                {{ t('refund.none') }}
            </p>
            <ul v-else class="divide-y divide-line border-t border-line">
                <li
                    v-for="refund in refunds"
                    :key="refund.id"
                    class="grid gap-1.5 px-4 py-3 text-sm wrap-anywhere"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold tabular-nums">{{
                            money(refund.amount)
                        }}</span>
                        <StatusBadge
                            entity="refunds"
                            :value="refund.status"
                            compact
                        />
                        <span class="text-ink-muted">{{
                            refund.refund_no
                        }}</span>
                    </div>
                    <p>{{ refund.reason }}</p>
                    <p class="text-xs text-ink-muted">
                        {{ t('correction.written') }}
                        {{ written(refund.created_by, refund.created_at) }}
                    </p>
                    <p v-if="refund.approved_at" class="text-xs text-ink-muted">
                        {{ t('credit.approved') }}
                        {{ written(refund.approved_by, refund.approved_at) }}
                    </p>
                    <p
                        v-if="refund.status === 'completed'"
                        class="text-xs text-ink-muted"
                    >
                        {{ t('refund.given') }} {{ given(refund) }}
                    </p>
                    <div
                        v-if="
                            decides &&
                            ['requested', 'approved'].includes(refund.status)
                        "
                        class="mt-1 flex flex-wrap gap-2"
                    >
                        <template v-if="refund.status === 'requested'">
                            <button
                                type="button"
                                class="ui-button ui-button-primary"
                                :disabled="busy"
                                @click="approve(refund)"
                            >
                                {{ t('credit.step.approved') }}
                            </button>
                            <button
                                type="button"
                                class="ui-button"
                                :disabled="busy"
                                @click="
                                    open(rejectRefundForm(t, building, refund))
                                "
                            >
                                {{ t('refund.reject') }}
                            </button>
                        </template>
                        <button
                            v-else
                            type="button"
                            class="ui-button ui-button-primary"
                            :disabled="busy"
                            @click="give(refund)"
                        >
                            {{ t('refund.give') }}
                        </button>
                    </div>
                    <p
                        v-else-if="manages && refund.status === 'requested'"
                        class="text-xs text-ink-muted"
                    >
                        {{ t('credit.waiting') }}
                    </p>
                </li>
            </ul>
        </DashboardPanel>
        <RecordCreateDialog
            v-if="form"
            ref="dialog"
            title-id="refund-title"
            :definition="form"
            @created="changed"
        />
    </div>
</template>
