<script setup lang="ts">
import {
    Activity,
    AlarmClock,
    ArrowLeftRight,
    Banknote,
    Building,
    Building2,
    CircleCheck,
    ClipboardCheck,
    FileText,
    Flag,
    Gauge,
    Package,
    Undo2,
    WalletCards,
} from '@lucide/vue';
import { computed, ref, watch, watchEffect } from 'vue';
import { useRouter } from 'vue-router';
import { readJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useWorkspace } from '@/composables/useWorkspace';
import AppShell from '@/layouts/AppShell.vue';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import CollectionsChart from './components/CollectionsChart.vue';
import InvoiceStatusChart from './components/InvoiceStatusChart.vue';
import RecentInvoices from './components/RecentInvoices.vue';
import type { Dashboard, Waiting } from './dashboard';

// The first page after signing in (Phase 11C): the organization's money, its
// bills and what waits for somebody, as far as the user reads them.
const { locale, t } = useLocale();
const { organization, chooseBuilding } = useWorkspace();
const { can } = useCan();
const router = useRouter();
watchEffect(() => {
    document.title = t('navigation.dashboard') + ' - GasFlow';
});

const shown = ref<Dashboard>();
const state = ref<'loading' | 'error' | 'ready'>('loading');
async function load(): Promise<void> {
    const asked = organization.value?.id;
    try {
        const answer = (await readJson('/api/v1/dashboard')) as {
            data: Dashboard;
        };
        // Another organization may be chosen meanwhile.
        if (asked === organization.value?.id) {
            shown.value = answer.data;
            state.value = 'ready';
        }
    } catch {
        state.value = 'error';
    }
}
watch(() => organization.value?.id, load, { immediate: true });

const number = (value: number): string => formatNumber(value, locale.value);
const money = (value: string): string =>
    formatMoney(Number(value), locale.value);
const cards = computed(() => {
    const data = shown.value;
    return [
        ...(data?.money
            ? [
                  {
                      label: t('dashboard.monthly_collected'),
                      value: money(data.money.collected),
                      icon: Banknote,
                  },
                  {
                      label: t('dashboard.due_total'),
                      value: money(data.money.due),
                      icon: WalletCards,
                  },
                  {
                      label: t('dashboard.overdue_total'),
                      value: money(data.money.overdue),
                      icon: AlarmClock,
                  },
              ]
            : []),
        ...(data?.places
            ? [
                  {
                      label: t('dashboard.buildings'),
                      value: number(data.places.buildings),
                      icon: Building,
                  },
                  {
                      label: t('dashboard.meters'),
                      value: number(data.places.meters),
                      icon: Gauge,
                  },
              ]
            : []),
        ...(data?.platform
            ? [
                  {
                      label: t('dashboard.organizations'),
                      value: number(data.platform.organizations),
                      icon: Building2,
                  },
                  {
                      label: t('dashboard.subscriptions'),
                      value: number(data.platform.subscriptions),
                      icon: Package,
                  },
                  {
                      label: t('dashboard.subscriptions_ending'),
                      value: number(data.platform.ending),
                      icon: AlarmClock,
                  },
                  {
                      label: t('dashboard.saas_unpaid'),
                      value: number(data.platform.unpaid),
                      icon: FileText,
                  },
              ]
            : []),
    ];
});
// Where each kind is looked after, and its picture.
const kinds = {
    overdue: ['building-invoices', AlarmClock],
    readings_late: ['building-readings', Activity],
    readings_review: ['building-readings', ClipboardCheck],
    supply_changes: ['building-supply-changes', ArrowLeftRight],
    bills: ['building-billing-cycles', FileText],
    disputes: ['building-disputes', Flag],
    refunds: ['building-refunds', Undo2],
} as const;
// A role held in a building only counts once that building is chosen.
async function open(item: Waiting): Promise<void> {
    const building = item.building.id;
    const to = router.resolve({
        name: kinds[item.kind][0],
        params: { building },
    });
    if (!can(to.meta.permission)) {
        await chooseBuilding(building);
    }
    await router.push(to);
}
</script>

<template>
    <AppShell :page-label="t('navigation.dashboard')">
        <div class="grid gap-3.5">
            <PageHeading
                :title="organization?.name ?? t('navigation.dashboard')"
            />
            <StatePanel
                v-if="state === 'loading'"
                state="loading"
                :title="t('module.loading')"
            />
            <StatePanel
                v-else-if="state === 'error' || !shown"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="load">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <StatePanel
                v-else-if="!cards.length"
                state="empty"
                :title="t('dashboard.nothing')"
            />
            <template v-else>
                <RouterLink
                    v-if="shown.platform?.license_ends"
                    :to="{ name: 'license' }"
                    role="alert"
                    class="rounded-panel border border-warning bg-surface p-4 text-sm font-semibold underline"
                >
                    {{
                        t('license.ends_soon').replace(
                            '{day}',
                            formatDate(
                                shown.platform.license_ends,
                                locale,
                                true,
                            ),
                        )
                    }}
                </RouterLink>
                <dl
                    class="grid grid-cols-1 gap-3.5 min-[25rem]:grid-cols-2"
                    :class="
                        cards.length > 4 ? 'xl:grid-cols-5' : 'xl:grid-cols-4'
                    "
                >
                    <StatCard
                        v-for="card in cards"
                        :key="card.label"
                        :label="card.label"
                        :value="card.value"
                        :icon="card.icon"
                    />
                </dl>

                <DashboardPanel
                    v-if="shown.attention"
                    :title="t('dashboard.attention_title')"
                    :subtitle="t('dashboard.attention_subtitle')"
                >
                    <template #action
                        ><UiBadge
                            :tone="
                                shown.attention.total ? 'warning' : 'success'
                            "
                            >{{
                                t('dashboard.attention_count').replace(
                                    '{count}',
                                    number(shown.attention.total),
                                )
                            }}</UiBadge
                        ></template
                    >
                    <ul
                        v-if="shown.attention.items.length"
                        class="grid gap-3 px-4 pb-4 sm:grid-cols-2 xl:grid-cols-4"
                    >
                        <li
                            v-for="item in shown.attention.items"
                            :key="item.kind + item.building.id"
                            class="flex items-start gap-2.5"
                        >
                            <span
                                class="grid size-7 shrink-0 place-items-center rounded-control bg-primary-soft text-primary"
                                ><component :is="kinds[item.kind][1]"
                            /></span>
                            <div class="min-w-0">
                                <RouterLink
                                    :to="{
                                        name: kinds[item.kind][0],
                                        params: { building: item.building.id },
                                    }"
                                    class="text-xs font-semibold text-ink underline"
                                    @click.prevent="open(item)"
                                    >{{
                                        t(
                                            `dashboard.waiting.${item.kind}`,
                                        ).replace('{count}', number(item.count))
                                    }}</RouterLink
                                >
                                <p class="text-xs text-ink-muted">
                                    {{ item.building.name }}
                                </p>
                            </div>
                        </li>
                    </ul>
                    <p
                        v-else
                        class="flex items-center gap-2 px-4 pb-4 text-sm text-ink-muted"
                    >
                        <CircleCheck class="size-4 text-success" />
                        {{ t('dashboard.attention_none') }}
                    </p>
                </DashboardPanel>

                <template v-if="shown.money">
                    <div
                        class="grid min-w-0 gap-3.5 xl:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]"
                    >
                        <DashboardPanel
                            :title="t('dashboard.collections_title')"
                            :subtitle="t('dashboard.collections_subtitle')"
                        >
                            <template #action
                                ><RouterLink
                                    v-if="can('billing.view')"
                                    :to="{ name: 'reports' }"
                                    class="ui-button"
                                    >{{ t('report.cash_book') }}</RouterLink
                                ></template
                            >
                            <CollectionsChart :months="shown.money.months" />
                        </DashboardPanel>
                        <DashboardPanel
                            :title="t('dashboard.invoice_status_title')"
                        >
                            <template #action
                                ><RouterLink
                                    v-if="can('billing.view')"
                                    :to="{ name: 'report-arrears' }"
                                    class="ui-button"
                                    >{{ t('report.arrears') }}</RouterLink
                                ></template
                            >
                            <InvoiceStatusChart
                                :statuses="shown.money.statuses"
                            />
                        </DashboardPanel>
                    </div>
                    <DashboardPanel
                        v-if="shown.money.recent.length"
                        id="recent-invoices"
                        class="scroll-mt-20"
                        :title="t('dashboard.recent')"
                    >
                        <RecentInvoices :bills="shown.money.recent" />
                    </DashboardPanel>
                </template>
            </template>
        </div>
    </AppShell>
</template>
