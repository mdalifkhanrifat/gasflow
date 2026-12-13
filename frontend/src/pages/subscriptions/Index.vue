<script setup lang="ts">
import { CircleCheck, Clock, Hourglass, Layers } from '@lucide/vue';
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import RecordHistory from '@/components/app/detail/RecordHistory.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatNumber } from '@/lib/format';
import {
    readTablePage,
    type TableSource,
    toSearchParams,
} from '@/lib/tableQuery';
import PlanViews from '../plans/PlanViews.vue';
import { textIn } from '../plans/plans';
import SubscribeDialog from './SubscribeDialog.vue';
import SubscriptionStatusDialog from './SubscriptionStatusDialog.vue';
import {
    platformSubscriptionsUrl,
    type Subscription,
    subscriptionDates,
    subscriptionEntity,
    subscriptionTerms,
    subscriptionUrl,
} from './subscriptions';
import { useSubscriptionWrites } from './useSubscriptionWrites';

// Building subscriptions (D77). Platform staff (platform.subscription.view)
// see every building's, with the platform's count per status, and with
// .manage move a running one from its row; an owner organization
// (subscription.view) reads those of its own buildings, never a grantee's.
const { t, locale } = useLocale();
const { can } = useCan();
const { statusLabel } = useStatusCatalogue();
const listing = useTemplateRef('listing');
const subscribeDialog = useTemplateRef('subscribeDialog');
const statusDialog = useTemplateRef('statusDialog');
const platform = computed(() => can('platform.subscription.view'));
const canManage = computed(
    () => platform.value && can('platform.subscription.manage'),
);
// Status code => how many, over the whole platform; null for an owner.
const statuses = ref<Record<string, number> | null>(null);
const { busy, write } = useSubscriptionWrites(() => listing.value?.reload());

watchEffect(() => {
    document.title = t('subscriptions.title') + ' - GasFlow';
});

function readStatuses(payload: unknown): Record<string, number> | null {
    const summary = (payload as { summary?: { statuses?: unknown } }).summary;
    if (typeof summary?.statuses !== 'object' || summary.statuses === null) {
        return null;
    }
    return Object.fromEntries(
        Object.entries(summary.statuses).map(([code, n]) => [code, Number(n)]),
    );
}

const source: TableSource<Subscription> = {
    load: async (query) => {
        const payload = await readJson(
            `${platform.value ? platformSubscriptionsUrl : '/api/v1/subscriptions'}?${toSearchParams(query).toString()}`,
        );
        statuses.value = platform.value ? readStatuses(payload) : null;
        return readTablePage(payload, (item) => item as Subscription);
    },
};

// The running ones by status, and how many ever.
const tiles = computed(() => {
    const value = statuses.value;
    if (!value) {
        return [];
    }
    const count = (code: string) =>
        formatNumber(value[code] ?? 0, locale.value);
    const total = Object.values(value).reduce((sum, n) => sum + n, 0);
    return [
        {
            label: t('subscriptions.total'),
            value: formatNumber(total, locale.value),
            icon: Layers,
        },
        {
            label: statusLabel(subscriptionEntity, 'active'),
            value: count('active'),
            icon: CircleCheck,
        },
        {
            label: statusLabel(subscriptionEntity, 'trial'),
            value: count('trial'),
            icon: Clock,
        },
        {
            label: t('subscriptions.overdue'),
            value: formatNumber(
                (value.past_due ?? 0) + (value.grace ?? 0),
                locale.value,
            ),
            note: `${statusLabel(subscriptionEntity, 'past_due')}: ${count('past_due')} · ${statusLabel(subscriptionEntity, 'grace')}: ${count('grace')}`,
            icon: Hourglass,
        },
    ];
});

const columns = computed<TableColumn<Subscription>[]>(() => [
    {
        key: 'building',
        label: t('subscriptions.building'),
        value: (row) => row.building.name,
        sortable: true,
    },
    ...(platform.value
        ? [
              {
                  key: 'organization',
                  label: t('module.organization'),
                  value: (row: Subscription) => row.organization?.name ?? '',
                  sortable: true,
              },
          ]
        : []),
    {
        key: 'plan',
        label: t('subscriptions.plan'),
        value: (row) => subscriptionTerms(row, locale.value, t, false),
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: subscriptionEntity,
        sortable: true,
    },
    {
        key: 'current_period_end',
        label: t('subscriptions.dates'),
        value: (row) => subscriptionDates(row, locale.value, t),
    },
    {
        key: 'starts_at',
        label: t('subscriptions.starts_at'),
        value: (row) => row.starts_at,
        type: 'date',
        sortable: true,
    },
]);

function toggleRenewal(row: Subscription): void {
    void write(
        subscriptionUrl(row, 'renewal'),
        { cancel_at_period_end: !row.cancel_at_period_end },
        t(
            row.cancel_at_period_end
                ? 'subscriptions.renewing'
                : 'subscriptions.ending_at_period_end',
        ),
    );
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="building-subscriptions.csv"
        :title="t('subscriptions.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-label="(row) => row.building.name"
    >
        <template #intro>
            <PlanViews current="subscriptions" />
            <p class="text-sm text-ink-muted">
                {{
                    t(
                        platform
                            ? 'subscriptions.platform_intro'
                            : 'subscriptions.owner_intro',
                    )
                }}
            </p>
            <dl
                v-if="tiles.length"
                class="grid grid-cols-2 gap-3.5 xl:grid-cols-4"
            >
                <StatCard
                    v-for="tile in tiles"
                    :key="tile.label"
                    :label="tile.label"
                    :value="tile.value"
                    :note="tile.note"
                    :icon="tile.icon"
                />
            </dl>
        </template>
        <template #record-details="{ row }">
            <RecordHistory
                :key="row.id"
                class="mt-5"
                type="subscription"
                :record="row"
            />
        </template>
        <template #row-actions="{ row }">
            <template v-if="canManage && row.is_running">
                <button
                    type="button"
                    class="table-action"
                    :title="t('subscriptions.change_status')"
                    :aria-label="
                        t('subscriptions.change_status') +
                        ': ' +
                        row.building.name
                    "
                    :disabled="busy"
                    @click="statusDialog?.open(row)"
                >
                    <CircleCheck />
                </button>
                <button
                    type="button"
                    class="table-action"
                    :title="
                        t(
                            row.cancel_at_period_end
                                ? 'subscriptions.keep_renewing'
                                : 'subscriptions.end_at_period_end',
                        )
                    "
                    :aria-label="
                        t(
                            row.cancel_at_period_end
                                ? 'subscriptions.keep_renewing'
                                : 'subscriptions.end_at_period_end',
                        ) +
                        ': ' +
                        row.building.name
                    "
                    :disabled="busy"
                    @click="toggleRenewal(row)"
                >
                    <Clock />
                </button>
                <button
                    type="button"
                    class="table-action"
                    :title="t('subscriptions.change_plan')"
                    :aria-label="
                        t('subscriptions.change_plan') +
                        ': ' +
                        textIn(row.plan.name, locale) +
                        ', ' +
                        row.building.name
                    "
                    :disabled="busy"
                    @click="subscribeDialog?.changePlan(row)"
                >
                    <Layers />
                </button>
            </template>
        </template>
    </ModuleListing>
    <SubscribeDialog ref="subscribeDialog" @changed="listing?.reload()" />
    <SubscriptionStatusDialog ref="statusDialog" @changed="listing?.reload()" />
</template>
