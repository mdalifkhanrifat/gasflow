<script setup lang="ts">
import { AlarmClock, CircleCheck, FilePlus2, Wallet } from '@lucide/vue';
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import { formatMoney, formatNumber } from '@/lib/format';
import {
    readTablePage,
    type TableSource,
    toSearchParams,
} from '@/lib/tableQuery';
import InvoiceSheet from './InvoiceSheet.vue';
import IssueInvoiceDialog from './IssueInvoiceDialog.vue';
import PaymentDialog from './PaymentDialog.vue';
import StatusMoveDialog from './StatusMoveDialog.vue';
import {
    billedTo,
    invoiceEntity,
    invoiceMoves,
    invoiceOf,
    invoiceUrl,
    isOpen,
    money,
    paymentEntity,
    planName,
    platformInvoicesUrl,
    type SaasInvoice,
    type SaasPayment,
} from './saasInvoices';

// SaaS invoices and payments (V7.37), apart from customer gas invoices.
// Platform staff (platform.subscription.view) see every building's, with the
// platform's count per status and what the open ones owe; with .manage they
// issue invoices, record payments, decide or refund them and void or mark an
// invoice overdue. An owner organization (subscription.view) reads those of
// its own buildings.
const { t, locale } = useLocale();
const { can } = useCan();
const { statusLabel } = useStatusCatalogue();
const { notify } = useToast();
const listing = useTemplateRef('listing');
const sheet = useTemplateRef('sheet');
const issueDialog = useTemplateRef('issueDialog');
const paymentDialog = useTemplateRef('paymentDialog');
const statusDialog = useTemplateRef('statusDialog');
const platform = computed(() => can('platform.subscription.view'));
const canManage = computed(
    () => platform.value && can('platform.subscription.manage'),
);
const baseUrl = computed(() =>
    platform.value ? platformInvoicesUrl : '/api/v1/saas-invoices',
);
interface Summary {
    statuses: Record<string, number>;
    outstanding: Record<string, string>;
}
const summary = ref<Summary | null>(null);
// The invoice open in the sheet, with its payments.
const shown = ref<SaasInvoice>();

watchEffect(() => {
    document.title = t('saas_invoices.title') + ' - GasFlow';
});

function readSummary(payload: unknown): Summary | null {
    const value = (payload as { summary?: Partial<Summary> }).summary;
    if (!value || typeof value.statuses !== 'object') {
        return null;
    }
    return {
        statuses: Object.fromEntries(
            Object.entries(value.statuses ?? {}).map(([code, n]) => [
                code,
                Number(n),
            ]),
        ),
        outstanding: { ...value.outstanding },
    };
}

const source: TableSource<SaasInvoice> = {
    load: async (query) => {
        const payload = await readJson(
            `${baseUrl.value}?${toSearchParams(query).toString()}`,
        );
        summary.value = readSummary(payload);
        return readTablePage(payload, (item) => item as SaasInvoice);
    },
};

const tiles = computed(() => {
    const value = summary.value;
    if (!value) {
        return [];
    }
    const count = (code: string) => value.statuses[code] ?? 0;
    const owed = Object.entries(value.outstanding);
    return [
        {
            label: t('saas_invoices.outstanding'),
            value: owed.length
                ? owed
                      .map(([currency, amount]) =>
                          formatMoney(Number(amount), locale.value, currency),
                      )
                      .join(' · ')
                : formatMoney(0, locale.value),
            note: t('saas_invoices.open_count').replace(
                '{count}',
                formatNumber(
                    count('issued') +
                        count('partially_paid') +
                        count('overdue'),
                    locale.value,
                ),
            ),
            icon: Wallet,
        },
        {
            label: statusLabel(invoiceEntity, 'overdue'),
            value: formatNumber(count('overdue'), locale.value),
            icon: AlarmClock,
        },
        {
            label: statusLabel(invoiceEntity, 'paid'),
            value: formatNumber(count('paid'), locale.value),
            icon: CircleCheck,
        },
    ];
});

const columns = computed<TableColumn<SaasInvoice>[]>(() => [
    {
        key: 'invoice_no',
        label: t('saas_invoices.invoice'),
        value: (row) => row.invoice_no,
        sortable: true,
    },
    {
        key: platform.value ? 'organization' : 'building',
        label: t(
            platform.value
                ? 'saas_invoices.billed_to'
                : 'subscriptions.building',
        ),
        value: (row) => billedTo(row),
        sortable: true,
    },
    {
        key: 'plan',
        label: t('subscriptions.plan'),
        value: (row) => planName(row, locale.value),
    },
    {
        key: 'total',
        label: t('saas_invoices.total'),
        value: (row) => Number(row.total),
        type: 'money',
        sortable: true,
    },
    {
        key: 'due',
        label: t('saas_invoices.due'),
        value: (row) => Number(row.due),
        type: 'money',
        sortable: true,
    },
    {
        key: 'due_at',
        label: t('saas_invoices.due_at'),
        value: (row) => row.due_at ?? '',
        type: 'date',
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: invoiceEntity,
        sortable: true,
    },
]);

async function show(row: SaasInvoice): Promise<void> {
    shown.value = row;
    sheet.value?.open();
    try {
        shown.value = invoiceOf(await readJson(`${baseUrl.value}/${row.id}`));
    } catch {
        notify(t('module.load_failed'), 'danger');
    }
}

// A write's answer: the invoice with its payments, kept in the sheet.
function changed(invoice: SaasInvoice): void {
    if (shown.value?.id === invoice.id) {
        shown.value = invoice;
    }
    void listing.value?.reload();
}

function moveInvoice(invoice: SaasInvoice): void {
    statusDialog.value?.open(
        {
            subject: invoice.invoice_no,
            entity: invoiceEntity,
            from: invoice.status,
            offered: invoiceMoves(invoice),
            reasonFor: ['void'],
            final: ['void'],
            url: invoiceUrl(invoice, '/status'),
        },
        'overdue',
    );
}

function movePayment(invoice: SaasInvoice, payment: SaasPayment): void {
    statusDialog.value?.open({
        subject: `${invoice.invoice_no} · ${money(payment.amount, invoice, locale.value)}`,
        entity: paymentEntity,
        from: payment.status,
        offered: ['succeeded', 'failed', 'refunded'],
        reasonFor: ['refunded'],
        final: ['failed', 'refunded'],
        url: invoiceUrl(invoice, `/payments/${payment.id}/status`),
    });
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="saas-invoices.csv"
        :title="t('saas_invoices.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-label="(row) => row.invoice_no"
        :view-record="show"
    >
        <template #intro>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <p class="max-w-prose text-sm text-ink-muted">
                    {{
                        t(
                            platform
                                ? 'saas_invoices.platform_intro'
                                : 'saas_invoices.owner_intro',
                        )
                    }}
                </p>
                <button
                    v-if="canManage"
                    type="button"
                    class="ui-button ui-button-primary"
                    @click="issueDialog?.open()"
                >
                    <FilePlus2 />
                    {{ t('saas_invoices.issue') }}
                </button>
            </div>
            <dl
                v-if="tiles.length"
                class="grid grid-cols-2 gap-3.5 sm:grid-cols-3"
            >
                <StatCard
                    v-for="(tile, index) in tiles"
                    :key="tile.label"
                    :class="{ 'col-span-2 sm:col-span-1': index === 0 }"
                    :label="tile.label"
                    :value="tile.value"
                    :note="tile.note"
                    :icon="tile.icon"
                />
            </dl>
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="canManage && isOpen(row)"
                type="button"
                class="table-action"
                :title="t('saas_invoices.record_payment')"
                :aria-label="
                    t('saas_invoices.record_payment') + ': ' + row.invoice_no
                "
                @click="paymentDialog?.open(row)"
            >
                <Wallet />
            </button>
        </template>
    </ModuleListing>
    <InvoiceSheet
        ref="sheet"
        :invoice="shown"
        :can-manage="canManage"
        @pay="paymentDialog?.open($event)"
        @move-invoice="moveInvoice"
        @move-payment="movePayment"
    />
    <template v-if="canManage">
        <IssueInvoiceDialog ref="issueDialog" @changed="changed" />
        <PaymentDialog ref="paymentDialog" @changed="changed" />
        <StatusMoveDialog ref="statusDialog" @changed="changed" />
    </template>
</template>
