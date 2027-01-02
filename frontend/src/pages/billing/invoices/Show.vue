<script setup lang="ts">
import { ArrowLeft, Printer } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { useRouter } from 'vue-router';
import { ApiError, readJson, writeJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatMoney } from '@/lib/format';
import AppShell from '@/layouts/AppShell.vue';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { usePaymentForm } from '../payments/payments';
import { type Invoice, invoicesUrl } from '../billing';
import Corrections from './Corrections.vue';
import GuestLink from './GuestLink.vue';
import InvoiceCopies from './InvoiceCopies.vue';
import InvoiceSheet from './InvoiceSheet.vue';

// One bill with its lines, as it is printed (billing.view). Whoever decides
// (meta.decides) voids it until it is issued; an issued one is corrected
// below the sheet, its payments are recorded here (meta.records) and its
// customer gets a link to it (meta.links).
const props = defineProps<{ building: string; invoice: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const router = useRouter();
const paymentDialog = useTemplateRef('paymentDialog');
const reasonDialog = useTemplateRef('reasonDialog');
const reasonForm = ref<RecordCreateDefinition>();
const url = `${invoicesUrl(props.building)}/${props.invoice}`;
const bill = ref<Invoice>();
const manages = ref(false);
const records = ref(false);
const decides = ref(false);
const links = ref(false);
const state = ref<'loading' | 'error' | 'missing' | 'ready'>('loading');
const { record, today } = usePricedBuilding(
    props.building,
    () => bill.value?.invoice_no ?? t('invoice.title'),
);

async function read(): Promise<void> {
    const answer = (await readJson(url)) as {
        data: Invoice;
        meta: {
            manages: boolean;
            decides: boolean;
            records: boolean;
            links: boolean;
        };
    };
    bill.value = answer.data;
    manages.value = answer.meta.manages;
    decides.value = answer.meta.decides;
    records.value = answer.meta.records;
    links.value = answer.meta.links;
}

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        await read();
        state.value = 'ready';
    } catch (error) {
        state.value =
            error instanceof ApiError && error.status === 404
                ? 'missing'
                : 'error';
    }
}
void load();

// After a correction; the bill stays on the page meanwhile.
async function refresh(): Promise<void> {
    try {
        await read();
    } catch {
        notify(t('module.load_failed'), 'danger');
    }
}

const issued = computed(
    () =>
        bill.value !== undefined &&
        !['draft', 'approved', 'void'].includes(bill.value.status),
);
const payable = computed(
    () => records.value && issued.value && Number(bill.value?.due ?? 0) > 0,
);
const { form: paymentForm, reset } = usePaymentForm({
    building: props.building,
    today,
    bill: () => bill.value,
    received: (payment) =>
        void router.push({
            name: 'building-payment',
            params: { building: props.building, payment: payment.id },
        }),
});
async function startPayment(): Promise<void> {
    reset();
    await paymentDialog.value?.open();
}
const voidable = computed(
    () =>
        decides.value &&
        ['draft', 'approved'].includes(bill.value?.status ?? ''),
);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value, bill.value?.currency);
// Three copies on one page, or the sheet alone.
const copies = ref(false);
async function print(three: boolean): Promise<void> {
    copies.value = three;
    await nextTick();
    window.print();
}

async function startEnd(status: 'void' | 'written_off'): Promise<void> {
    reasonForm.value = {
        label: t(status === 'void' ? 'invoice.void' : 'invoice.write_off'),
        description:
            status === 'void'
                ? t('invoice.void_hint')
                : t('invoice.write_off_hint').replace(
                      '{amount}',
                      money(bill.value?.due ?? '0'),
                  ),
        fields: [{ name: 'reason', label: t('meters.reason') }],
        save: async (values) => {
            await writeJson(`${url}/status`, { ...values, status });
            await refresh();
        },
    };
    await nextTick();
    await reasonDialog.value?.open();
}
</script>

<template>
    <ServiceNotice
        v-if="state === 'missing'"
        mode="missing"
        :heading="t('invoice.not_found')"
        :description="t('invoice.not_found_description')"
        :return-to="{ name: 'building-invoices', params: { building } }"
    />
    <AppShell v-else :page-label="t('invoice.title')">
        <StatePanel
            v-if="state === 'loading'"
            state="loading"
            :title="t('module.loading')"
        />
        <StatePanel
            v-else-if="!bill"
            state="error"
            :title="t('module.load_failed')"
        >
            <button type="button" class="ui-button" @click="load">
                {{ t('module.retry') }}
            </button>
        </StatePanel>
        <div v-else class="grid min-w-0 gap-4">
            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <RouterLink
                    :to="{
                        name: 'building-billing-cycle',
                        params: { building, cycle: bill.billing_cycle_id },
                    }"
                    class="ui-button"
                >
                    <ArrowLeft />
                    {{ t('invoice.back') }}
                </RouterLink>
                <div class="ms-auto flex flex-wrap gap-2">
                    <RouterLink
                        v-if="issued"
                        :to="{
                            name: 'building-customer-account',
                            params: { building, customer: bill.customer_id },
                        }"
                        class="ui-button"
                    >
                        {{ t('account.title') }}
                    </RouterLink>
                    <button
                        v-if="payable"
                        type="button"
                        class="ui-button"
                        @click="startPayment"
                    >
                        {{ t('payment.add') }}
                    </button>
                    <button
                        v-if="voidable"
                        type="button"
                        class="ui-button"
                        @click="startEnd('void')"
                    >
                        {{ t('invoice.void') }}
                    </button>
                    <button
                        v-if="decides && issued && Number(bill.due ?? 0) > 0"
                        type="button"
                        class="ui-button"
                        @click="startEnd('written_off')"
                    >
                        {{ t('invoice.write_off') }}
                    </button>
                    <button
                        v-if="issued"
                        type="button"
                        class="ui-button"
                        @click="print(true)"
                    >
                        <Printer />
                        {{ t('invoice.print_copies') }}
                    </button>
                    <button
                        type="button"
                        class="ui-button ui-button-primary"
                        @click="print(false)"
                    >
                        <Printer />
                        {{ t('invoice.print') }}
                    </button>
                </div>
            </div>

            <InvoiceSheet
                :class="{ 'print:hidden': copies }"
                :bill="bill"
                :building="record?.name"
                :timezone="record?.timezone"
            />
            <InvoiceCopies
                v-if="copies"
                :bill="bill"
                :building="record?.name"
                :timezone="record?.timezone"
            />
            <GuestLink v-if="links && issued" :invoice-url="url" />
            <Corrections
                v-if="issued"
                :building="building"
                :invoice="bill"
                :manages="manages"
                :decides="decides"
                @changed="refresh"
            />
        </div>
        <RecordCreateDialog
            v-if="payable"
            ref="paymentDialog"
            title-id="invoice-payment-title"
            :definition="paymentForm"
            @created="notify(t('module.saved'))"
        />
        <RecordCreateDialog
            v-if="reasonForm"
            ref="reasonDialog"
            title-id="invoice-void-title"
            :definition="reasonForm"
            @created="notify(t('module.saved'))"
        />
    </AppShell>
</template>
