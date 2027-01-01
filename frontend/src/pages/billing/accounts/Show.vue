<script setup lang="ts">
import { ArrowLeft, Printer } from '@lucide/vue';
import { computed, ref, useTemplateRef } from 'vue';
import { useRouter } from 'vue-router';
import { ApiError, readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import RecordCreateDialog from '@/components/app/modules/RecordCreateDialog.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import AppShell from '@/layouts/AppShell.vue';
import { formatDate, formatMoney } from '@/lib/format';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';
import { buildingsUrl } from '../../buildings/buildings';
import { dayIn } from '../../meters/meters';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { usePaymentForm } from '../payments/payments';

// What a customer was billed and paid in a building, newest first, with the
// balance after each (billing.view, Phase 9C). Below zero it is an advance.
interface Entry {
    kind:
        | 'invoice'
        | 'credit_note'
        | 'payment'
        | 'refund'
        | 'installment'
        | 'write_off';
    at: string;
    no: string;
    id: string;
    vendor: string | null;
    amount: string;
    balance: string;
}
interface Account {
    customer: { id: number; name: string; flat: string | null };
    currency: string;
    billed: string;
    credited: string;
    paid: string;
    refunded: string;
    installments: string;
    written_off: string;
    balance: string;
    entries: Entry[];
}

const props = defineProps<{ building: string; customer: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const router = useRouter();
const dialog = useTemplateRef('dialog');
const account = ref<Account>();
const manages = ref(false);
const state = ref<'loading' | 'error' | 'missing' | 'ready'>('loading');
const { record, today } = usePricedBuilding(
    props.building,
    () => account.value?.customer.name ?? t('account.title'),
);

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        const answer = (await readJson(
            `${buildingsUrl}/${props.building}/customers/${props.customer}/account`,
        )) as { data: Account; meta: { manages: boolean } };
        account.value = answer.data;
        manages.value = answer.meta.manages;
        state.value = 'ready';
    } catch (error) {
        state.value =
            error instanceof ApiError && error.status === 404
                ? 'missing'
                : 'error';
    }
}
void load();

const { form, reset } = usePaymentForm({
    building: props.building,
    today,
    customer: () => account.value?.customer,
    received: (payment) =>
        void router.push({
            name: 'building-payment',
            params: { building: props.building, payment: payment.id },
        }),
});
async function open(): Promise<void> {
    reset();
    await dialog.value?.open();
}

const money = (value: string): string =>
    formatMoney(Number(value), locale.value, account.value?.currency);
const advance = computed(() => Number(account.value?.balance ?? 0) < 0);
const sums = computed(() =>
    account.value
        ? [
              [t('account.billed'), money(account.value.billed)],
              ...(Number(account.value.installments) > 0
                  ? [
                        [
                            t('installation.direct'),
                            money(account.value.installments),
                        ],
                    ]
                  : []),
              [t('invoice.credited'), money(account.value.credited)],
              [t('account.paid'), money(account.value.paid)],
              ...(Number(account.value.refunded) > 0
                  ? [[t('account.refunded'), money(account.value.refunded)]]
                  : []),
              ...(Number(account.value.written_off) > 0
                  ? [
                        [
                            t('invoice.written_off'),
                            money(account.value.written_off),
                        ],
                    ]
                  : []),
              [
                  t(advance.value ? 'payment.advance' : 'invoice.due'),
                  money(account.value.balance.replace('-', '')),
              ],
          ]
        : [],
);
const columns = computed(() => [
    { label: t('account.day') },
    { label: t('account.entry') },
    { label: t('dashboard.amount'), align: 'end' as const },
    { label: t('account.balance'), align: 'end' as const },
]);
const day = (at: string): string =>
    formatDate(
        dayIn(record.value?.timezone ?? 'Asia/Dhaka', at),
        locale.value,
        true,
    );
const link = (entry: Entry) =>
    ['payment', 'refund', 'installment'].includes(entry.kind)
        ? {
              name: 'building-payment',
              params: { building: props.building, payment: entry.id },
          }
        : {
              name: 'building-invoice',
              params: { building: props.building, invoice: entry.id },
          };
const print = (): void => window.print();
</script>

<template>
    <ServiceNotice
        v-if="state === 'missing'"
        mode="missing"
        :heading="t('account.not_found')"
        :description="t('account.not_found_description')"
        :return-to="{ name: 'building-payments', params: { building } }"
    />
    <AppShell v-else :page-label="t('account.title')">
        <StatePanel
            v-if="state === 'loading'"
            state="loading"
            :title="t('module.loading')"
        />
        <StatePanel
            v-else-if="!account"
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
                    :to="{ name: 'building-payments', params: { building } }"
                    class="ui-button"
                >
                    <ArrowLeft />
                    {{ t('navigation.payments') }}
                </RouterLink>
                <div class="ms-auto flex flex-wrap gap-2">
                    <button type="button" class="ui-button" @click="print">
                        <Printer />
                        {{ t('invoice.print') }}
                    </button>
                    <button
                        v-if="manages"
                        type="button"
                        class="ui-button ui-button-primary"
                        @click="open"
                    >
                        {{ t('payment.add') }}
                    </button>
                </div>
            </div>
            <article
                class="invoice-sheet min-w-0 rounded-panel border border-line bg-surface text-ink shadow-panel print:rounded-none print:border-0 print:shadow-none"
            >
                <header class="border-b border-line p-4 sm:p-6 print:p-4">
                    <h1 class="text-page-title font-bold wrap-anywhere">
                        {{ account.customer.name }}
                    </h1>
                    <p class="mt-1 text-xs text-ink-muted">
                        {{ t('account.title') }}
                        <template v-if="record"> · {{ record.name }}</template>
                        · {{ t('module.flat') }}
                        {{ account.customer.flat ?? '–' }}
                    </p>
                </header>
                <dl
                    class="grid grid-cols-2 gap-4 p-4 sm:grid-cols-4 sm:p-6 print:grid-cols-4 print:p-4"
                >
                    <div v-for="[label, value] in sums" :key="label">
                        <dt class="text-xs text-ink-muted">{{ label }}</dt>
                        <dd
                            class="mt-1 text-field-output font-semibold wrap-anywhere tabular-nums"
                        >
                            {{ value }}
                        </dd>
                    </div>
                </dl>
                <div
                    class="border-t border-line max-[30rem]:[--table-padding-inline:0.3125rem]"
                >
                    <DataTable
                        :label="t('account.title')"
                        :columns="columns"
                        :rows="account.entries"
                        :row-key="(entry) => `${entry.kind} ${entry.no}`"
                    >
                        <template #default="{ row: entry }">
                            <td class="whitespace-nowrap">
                                {{ day(entry.at) }}
                            </td>
                            <th scope="row" class="text-start font-medium">
                                {{ t(`account.kind.${entry.kind}`) }}
                                <RouterLink
                                    :to="link(entry)"
                                    class="block text-xs font-normal wrap-anywhere text-ink-muted underline"
                                    >{{ entry.no }}</RouterLink
                                >
                            </th>
                            <td class="text-end whitespace-nowrap tabular-nums">
                                {{ money(entry.amount) }}
                            </td>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                            >
                                {{ money(entry.balance) }}
                            </td>
                        </template>
                    </DataTable>
                </div>
            </article>
        </div>
        <RecordCreateDialog
            v-if="manages && account"
            ref="dialog"
            title-id="account-payment-title"
            :definition="form"
            @created="notify(t('module.saved'))"
        />
    </AppShell>
</template>
