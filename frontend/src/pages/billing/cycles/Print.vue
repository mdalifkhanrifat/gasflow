<script setup lang="ts">
import { ArrowLeft, Printer } from '@lucide/vue';
import { computed, ref } from 'vue';
import { ApiError, readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import { useLocale } from '@/composables/useLocale';
import AppShell from '@/layouts/AppShell.vue';
import { formatMonth, formatNumber } from '@/lib/format';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';
import { usePricedBuilding } from '../../tariffs/tariffs';
import { type BillingCycle, cyclesUrl, type Invoice } from '../billing';
import InvoiceCopies from '../invoices/InvoiceCopies.vue';

// Every issued bill of a month in three copies, one A4 page a bill. Says
// which paper to put in, and how many pages, before it prints.
const props = defineProps<{ building: string; cycle: string }>();
// A bill of more lines than this may need a second page for its third copy.
const LINES = 8;
const ISSUED = ['issued', 'partially_paid', 'paid', 'overdue'];
const { t, locale } = useLocale();
const url = `${cyclesUrl(props.building)}/${props.cycle}`;
const month = ref<BillingCycle>();
const bills = ref<Invoice[]>([]);
const state = ref<'loading' | 'error' | 'missing' | 'ready'>('loading');
const title = computed(() =>
    month.value
        ? t('cycle.of').replace(
              '{month}',
              formatMonth(
                  `${month.value.year}-${String(month.value.month).padStart(2, '0')}`,
                  locale.value,
              ),
          )
        : t('navigation.cycles'),
);
const { record } = usePricedBuilding(props.building, title);
const long = computed(
    () =>
        bills.value.filter((bill) => (bill.lines?.length ?? 0) > LINES).length,
);

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        month.value = ((await readJson(url)) as { data: BillingCycle }).data;
        const all: Invoice[] = [];
        for (let page = 1, last = 1; page <= last; page++) {
            const answer = (await readJson(
                `${url}/invoices?include=lines&per_page=100&page=${page}&filter[status]=${ISSUED.join(',')}`,
            )) as { data: Invoice[]; meta: { last_page: number } };
            all.push(...answer.data);
            last = answer.meta.last_page;
        }
        bills.value = all;
        state.value = 'ready';
    } catch (error) {
        state.value =
            error instanceof ApiError && error.status === 404
                ? 'missing'
                : 'error';
    }
}
void load();

const count = (text: string, value: number): string =>
    text.replace('{count}', formatNumber(value, locale.value));
const print = (): void => window.print();
</script>

<template>
    <ServiceNotice
        v-if="state === 'missing'"
        mode="missing"
        :heading="t('print_month.not_found')"
        :description="t('invoice.not_found_description')"
        :return-to="{ name: 'building-billing-cycles', params: { building } }"
    />
    <AppShell v-else :page-label="t('print_month.title')">
        <StatePanel
            v-if="state === 'loading'"
            state="loading"
            :title="t('module.loading')"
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
        <div v-else class="grid min-w-0 gap-4">
            <RouterLink
                :to="{
                    name: 'building-billing-cycle',
                    params: { building, cycle },
                }"
                class="ui-button justify-self-start print:hidden"
            >
                <ArrowLeft />
                {{ t('invoice.back') }}
            </RouterLink>
            <section
                class="grid max-w-2xl gap-4 rounded-panel border border-line bg-surface p-4 text-sm text-ink shadow-panel sm:p-6 print:hidden"
            >
                <div>
                    <h1 class="text-page-title font-bold">
                        {{ t('print_month.title') }}
                    </h1>
                    <p class="mt-1 text-ink-muted">
                        {{ title }}
                        <template v-if="record"> · {{ record.name }}</template>
                    </p>
                </div>
                <p v-if="!bills.length">{{ t('print_month.none') }}</p>
                <template v-else>
                    <dl class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <dt class="text-xs text-ink-muted">
                                {{ t('print_month.paper') }}
                            </dt>
                            <dd class="mt-1 text-field-output font-semibold">
                                {{ t('print_month.a4') }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-ink-muted">
                                {{ t('print_month.pages') }}
                            </dt>
                            <dd class="mt-1 text-field-output font-semibold">
                                {{
                                    count(t('print_month.count'), bills.length)
                                }}
                            </dd>
                        </div>
                    </dl>
                    <p class="text-ink-muted">{{ t('print_month.hint') }}</p>
                    <p v-if="long" class="text-ink-muted">
                        {{ count(t('print_month.long'), long) }}
                    </p>
                    <button
                        type="button"
                        class="ui-button ui-button-primary justify-self-start"
                        @click="print"
                    >
                        <Printer />
                        {{ t('invoice.print_copies') }}
                    </button>
                </template>
            </section>
            <div class="hidden print:block">
                <InvoiceCopies
                    v-for="bill in bills"
                    :key="bill.id"
                    :bill="bill"
                    :building="record?.name"
                    :timezone="record?.timezone"
                />
            </div>
        </div>
    </AppShell>
</template>
