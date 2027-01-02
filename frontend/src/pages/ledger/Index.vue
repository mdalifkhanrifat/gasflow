<script setup lang="ts">
import { Download, LockKeyhole, Printer } from '@lucide/vue';
import { computed, ref, useTemplateRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import DataTable from '@/components/app/tables/DataTable.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import AppShell from '@/layouts/AppShell.vue';
import { downloadCsv } from '@/lib/downloadCsv';
import { formatMoney, formatMonth, formatNumber } from '@/lib/format';
import type { LedgerAccount, TrialBalance } from './ledger';

// The books of the organization in a month: what each account held, and the
// month to close next (ledger.close, Phase 9G). Nothing is written by hand.
const { t, locale } = useLocale();
const route = useRoute();
const router = useRouter();
const confirm = useTemplateRef('confirm');
const books = ref<TrialBalance>();
const state = ref<'loading' | 'error' | 'ready'>('loading');

async function load(): Promise<void> {
    const month = String(route.query.month ?? '');
    try {
        const answer = (await readJson(
            `/api/v1/ledger/trial-balance${month ? `?month=${encodeURIComponent(month)}` : ''}`,
        )) as TrialBalance;
        // Another month may be chosen meanwhile.
        if (month === String(route.query.month ?? '')) {
            books.value = answer;
            state.value = 'ready';
        }
    } catch {
        state.value = 'error';
    }
}
watch(() => route.query.month, load, { immediate: true });
const month = computed({
    get: () => books.value?.data.month ?? '',
    set: (value: string) => void router.replace({ query: { month: value } }),
});

const total = (side: 'debit' | 'credit'): string =>
    (books.value?.data.accounts ?? [])
        .reduce(
            (sum, account) => sum + Math.round(Number(account[side]) * 100),
            0,
        )
        .toString();
const rows = computed<(LedgerAccount | 'total')[]>(() => [
    ...(books.value?.data.accounts ?? []),
    'total',
]);
const columns = computed(() => [
    { label: t('ledger.account') },
    { label: t('ledger.opening'), align: 'end' as const },
    { label: t('ledger.debit'), align: 'end' as const },
    { label: t('ledger.credit'), align: 'end' as const },
    { label: t('ledger.closing'), align: 'end' as const },
]);
const money = (value: number): string => formatMoney(value, locale.value);
// A balance says its side; nothing is a dash.
function balance(value: string): string {
    const amount = Number(value);
    return amount === 0
        ? '–'
        : `${money(Math.abs(amount))} ${t(amount > 0 ? 'ledger.dr' : 'ledger.cr')}`;
}
const moved = (value: string): string =>
    Number(value) === 0 ? '–' : money(Number(value));

const { busy, write } = useRecordWrite(
    (payload) => payload,
    () => void load(),
);
async function close(next: string): Promise<void> {
    const name = formatMonth(next, locale.value);
    const title = t('ledger.close').replace('{month}', name);
    if (
        await confirm.value?.ask({
            title,
            message: t('ledger.close_confirm').replace('{month}', name),
            confirm: title,
        })
    ) {
        await write(
            '/api/v1/ledger/closings',
            { month: next },
            t('module.saved'),
            { method: 'POST' },
        );
    }
}
const print = (): void => window.print();
// Opening and closing are debit less credit: below zero is a credit balance.
function download(): void {
    const shown = books.value?.data;
    if (shown) {
        downloadCsv(`trial-balance-${shown.month}.csv`, [
            [t('ledger.code'), ...columns.value.map((column) => column.label)],
            ...shown.accounts.map((account) => [
                account.code,
                t(`ledger.accounts.${account.purpose}`),
                account.opening,
                account.debit,
                account.credit,
                account.closing,
            ]),
            [
                '',
                t('ledger.total'),
                '',
                (Number(total('debit')) / 100).toFixed(2),
                (Number(total('credit')) / 100).toFixed(2),
                '',
            ],
        ]);
    }
}
</script>

<template>
    <AppShell :page-label="t('navigation.ledger')">
        <StatePanel
            v-if="state === 'loading'"
            state="loading"
            :title="t('module.loading')"
        />
        <StatePanel
            v-else-if="state === 'error' || !books"
            state="error"
            :title="t('module.load_failed')"
        >
            <button type="button" class="ui-button" @click="load">
                {{ t('module.retry') }}
            </button>
        </StatePanel>
        <StatePanel
            v-else-if="!books.meta.months.length"
            state="empty"
            :title="t('ledger.empty')"
            :description="t('ledger.empty_description')"
        />
        <div v-else class="grid min-w-0 gap-4">
            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <NativeSelect v-model="month" :aria-label="t('ledger.month')">
                    <option
                        v-for="value in books.meta.months"
                        :key="value"
                        :value="value"
                    >
                        {{ formatMonth(value, locale) }}
                    </option>
                </NativeSelect>
                <div class="ms-auto flex flex-wrap gap-2">
                    <button type="button" class="ui-button" @click="download">
                        <Download />
                        {{ t('module.export') }}
                    </button>
                    <button type="button" class="ui-button" @click="print">
                        <Printer />
                        {{ t('invoice.print') }}
                    </button>
                    <button
                        v-if="books.meta.closable && !books.meta.gaps"
                        type="button"
                        class="ui-button ui-button-primary"
                        :disabled="busy"
                        @click="close(books.meta.closable)"
                    >
                        <LockKeyhole />
                        {{
                            t('ledger.close').replace(
                                '{month}',
                                formatMonth(books.meta.closable, locale),
                            )
                        }}
                    </button>
                </div>
            </div>
            <p
                v-if="books.meta.gaps"
                role="alert"
                class="text-sm text-danger print:hidden"
            >
                {{
                    t('ledger.gaps').replace(
                        '{count}',
                        formatNumber(books.meta.gaps, locale),
                    )
                }}
            </p>
            <article
                class="invoice-sheet min-w-0 rounded-panel border border-line bg-surface text-ink shadow-panel print:rounded-none print:border-0 print:shadow-none"
            >
                <header
                    class="flex flex-wrap items-start justify-between gap-3 border-b border-line p-4 sm:p-6 print:p-4"
                >
                    <div>
                        <h1 class="text-page-title font-bold">
                            {{ t('ledger.trial_balance') }}
                        </h1>
                        <p class="mt-1 text-xs text-ink-muted">
                            {{ books.meta.organization }} ·
                            {{ formatMonth(books.data.month, locale) }}
                        </p>
                    </div>
                    <UiBadge :tone="books.data.closed ? 'neutral' : 'success'">
                        {{
                            t(
                                books.data.closed
                                    ? 'ledger.closed'
                                    : 'ledger.open',
                            )
                        }}
                    </UiBadge>
                </header>
                <DataTable
                    class="module-listing-table"
                    :label="t('ledger.trial_balance')"
                    :columns="columns"
                    :rows="rows"
                    :row-key="(row) => (row === 'total' ? row : row.code)"
                >
                    <template #default="{ row }">
                        <template v-if="row === 'total'">
                            <th
                                scope="row"
                                data-cell="primary"
                                class="text-start font-semibold max-sm:col-span-full max-sm:w-full"
                            >
                                {{ t('ledger.total') }}
                            </th>
                            <td></td>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                                :data-label="t('ledger.debit')"
                            >
                                {{ money(Number(total('debit')) / 100) }}
                            </td>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                                :data-label="t('ledger.credit')"
                            >
                                {{ money(Number(total('credit')) / 100) }}
                            </td>
                            <td></td>
                        </template>
                        <template v-else>
                            <th
                                scope="row"
                                data-cell="primary"
                                class="text-start font-medium max-sm:col-span-full max-sm:w-full sm:whitespace-nowrap"
                            >
                                <RouterLink
                                    :to="{
                                        name: 'ledger-account',
                                        params: {
                                            month: books.data.month,
                                            account: row.purpose,
                                        },
                                    }"
                                    class="underline"
                                    >{{
                                        t(`ledger.accounts.${row.purpose}`)
                                    }}</RouterLink
                                >
                                <span class="ms-1 text-xs text-ink-muted">{{
                                    row.code
                                }}</span>
                            </th>
                            <td
                                class="text-end whitespace-nowrap tabular-nums"
                                :data-label="t('ledger.opening')"
                            >
                                {{ balance(row.opening) }}
                            </td>
                            <td
                                class="text-end whitespace-nowrap tabular-nums"
                                :data-label="t('ledger.debit')"
                            >
                                {{ moved(row.debit) }}
                            </td>
                            <td
                                class="text-end whitespace-nowrap tabular-nums"
                                :data-label="t('ledger.credit')"
                            >
                                {{ moved(row.credit) }}
                            </td>
                            <td
                                class="text-end font-semibold whitespace-nowrap tabular-nums"
                                :data-label="t('ledger.closing')"
                            >
                                {{ balance(row.closing) }}
                            </td>
                        </template>
                    </template>
                </DataTable>
            </article>
            <p class="text-sm text-ink-muted print:hidden">
                {{ t('ledger.intro') }}
            </p>
        </div>
        <ConfirmDialog ref="confirm" title-id="ledger-close-title" />
    </AppShell>
</template>
