<script setup lang="ts">
import { ArrowRightLeft } from '@lucide/vue';
import { computed, ref, useTemplateRef } from 'vue';
import { readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatNumber } from '@/lib/format';
import { readTablePage } from '@/lib/tableQuery';
import BuildingSubscriptionPanel from '../subscriptions/BuildingSubscriptionPanel.vue';
import SubscribeDialog from '../subscriptions/SubscribeDialog.vue';
import SubscriptionStatusDialog from '../subscriptions/SubscriptionStatusDialog.vue';
import {
    platformSubscriptionsUrl,
    type Subscription,
    subscriptionUrl,
} from '../subscriptions/subscriptions';
import { useSubscriptionWrites } from '../subscriptions/useSubscriptionWrites';
import type { DirectoryBuilding, DirectoryOrganization } from './directory';
import type { OrganizationType } from './organizationTypes';

// One organization of the directory: its figures and the buildings it owns,
// each with its running subscription and plan (read through the directory
// lookup, D73-4), and from here the switch into it to look inside. With
// platform.subscription.view each building shows its subscriptions (the
// running one and its history, D77); with .manage the platform puts it on a
// plan, moves its status, its renewal and its plan from here.
const PAGE_SIZE = 100;
defineProps<{ canSwitch: (row: DirectoryOrganization) => boolean }>();
const emit = defineEmits<{ switch: [row: DirectoryOrganization] }>();
const { t, locale } = useLocale();
const { can } = useCan();
const dialog = useTemplateRef('dialog');
const subscribeDialog = useTemplateRef('subscribeDialog');
const statusDialog = useTemplateRef('statusDialog');
const canViewSubscriptions = computed(() =>
    can(['platform.subscription.view', 'platform.subscription.manage']),
);
const canManageSubscriptions = computed(() =>
    can('platform.subscription.manage'),
);
// The organization's subscriptions, newest first; null when not read.
const subscriptions = ref<Subscription[] | null>(null);
const { busy, write } = useSubscriptionWrites(() => refresh());
const organization = ref<DirectoryOrganization>();
const buildings = ref<DirectoryBuilding[]>([]);
const total = ref(0);
const state = ref<'loading' | 'error' | 'ready'>('loading');
let request = 0;

const facts = computed(() => {
    const row = organization.value;
    if (!row) {
        return [];
    }
    return [
        { label: t('organizations.code'), value: row.code },
        {
            label: t('module.type'),
            value: t(
                `organizations.type.${row.organization_type as OrganizationType}`,
            ),
        },
        {
            label: t('organizations.members'),
            value: formatNumber(row.member_count, locale.value),
        },
        {
            label: t('organizations.created'),
            value: formatDate(row.created_at, locale.value, true),
        },
    ];
});

async function load(row: DirectoryOrganization): Promise<void> {
    const current = ++request;
    state.value = 'loading';
    try {
        const [page] = await Promise.all([
            readJson(
                `/api/v1/platform/organizations/${encodeURIComponent(row.id)}/buildings?sort=name&per_page=${PAGE_SIZE}`,
            ).then((payload) =>
                readTablePage(payload, (item) => item as DirectoryBuilding),
            ),
            loadSubscriptions(row, current),
        ]);
        if (current === request) {
            buildings.value = page.rows;
            total.value = page.total;
            state.value = 'ready';
        }
    } catch {
        if (current === request) {
            state.value = 'error';
        }
    }
}

// The organization's latest subscriptions (all its buildings, newest first).
async function loadSubscriptions(
    row: DirectoryOrganization,
    current: number,
): Promise<void> {
    if (!canViewSubscriptions.value) {
        return;
    }
    const page = readTablePage(
        await readJson(
            `${platformSubscriptionsUrl}?filter[organization]=${encodeURIComponent(row.id)}&sort=-starts_at&per_page=${PAGE_SIZE}`,
        ),
        (item) => item as Subscription,
    );
    if (current === request) {
        subscriptions.value = page.rows;
    }
}

function subscriptionsOf(building: DirectoryBuilding): Subscription[] {
    return (subscriptions.value ?? []).filter(
        (row) => row.building.id === building.id,
    );
}

function toggleRenewal(subscription: Subscription): void {
    void write(
        subscriptionUrl(subscription, 'renewal'),
        { cancel_at_period_end: !subscription.cancel_at_period_end },
        t(
            subscription.cancel_at_period_end
                ? 'subscriptions.renewing'
                : 'subscriptions.ending_at_period_end',
        ),
    );
}

function refresh(): void {
    if (organization.value) {
        void loadSubscriptions(organization.value, request);
    }
}

function open(row: DirectoryOrganization): void {
    organization.value = row;
    buildings.value = [];
    subscriptions.value = null;
    total.value = 0;
    dialog.value?.open();
    void load(row);
}

function place(building: DirectoryBuilding): string {
    return [building.code, building.city].filter(Boolean).join(' · ');
}

function plan(building: DirectoryBuilding): string {
    const subscription = building.subscription;
    return subscription
        ? t('organizations.plan_version')
              .replace('{plan}', subscription.plan.name)
              .replace(
                  '{version}',
                  formatNumber(subscription.plan.version_no, locale.value),
              ) +
              ' · ' +
              t(`organizations.interval.${subscription.billing_interval}`)
        : '';
}

function period(building: DirectoryBuilding): string {
    const end = building.subscription?.current_period_end;
    return end
        ? t('organizations.period_end').replace(
              '{date}',
              formatDate(end, locale.value, true),
          )
        : '';
}

function switchInto(): void {
    if (organization.value) {
        emit('switch', organization.value);
        dialog.value?.close();
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="directory-buildings-title"
        layout="sheet"
        :title="organization?.name ?? t('organizations.buildings')"
        :description="t('organizations.buildings_description')"
    >
        <template v-if="organization">
            <div class="mb-4 flex items-center gap-2">
                <StatusBadge
                    entity="organizations"
                    :value="organization.status"
                />
            </div>
            <dl class="mb-5 grid gap-3 sm:grid-cols-2">
                <div v-for="fact in facts" :key="fact.label">
                    <dt class="text-field-label text-ink-muted">
                        {{ fact.label }}
                    </dt>
                    <dd class="text-field-output font-medium text-ink">
                        {{ fact.value }}
                    </dd>
                </div>
            </dl>

            <h3 class="mb-2 font-semibold">
                {{ t('organizations.buildings') }}
                <span class="text-ink-muted"
                    >({{
                        formatNumber(organization.building_count, locale)
                    }})</span
                >
            </h3>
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
                <button
                    type="button"
                    class="ui-button"
                    @click="load(organization)"
                >
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <StatePanel
                v-else-if="!buildings.length"
                state="empty"
                :title="t('organizations.no_buildings')"
            />
            <template v-else>
                <ul class="grid gap-2">
                    <li
                        v-for="building in buildings"
                        :key="building.id"
                        class="rounded-panel border border-line px-4 py-3"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-ink">
                                    {{ building.name }}
                                </p>
                                <p class="text-xs text-ink-muted">
                                    {{ place(building) }}
                                </p>
                            </div>
                            <StatusBadge
                                entity="buildings"
                                :value="building.status"
                                compact
                            />
                        </div>
                        <BuildingSubscriptionPanel
                            v-if="subscriptions"
                            :subscriptions="subscriptionsOf(building)"
                            :can-manage="canManageSubscriptions"
                            :busy="busy"
                            @subscribe="subscribeDialog?.subscribe(building)"
                            @status="statusDialog?.open($event)"
                            @renewal="toggleRenewal"
                            @plan="subscribeDialog?.changePlan($event)"
                        />
                        <div
                            v-else-if="building.subscription"
                            class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm"
                        >
                            <StatusBadge
                                entity="building_subscriptions"
                                :value="building.subscription.status"
                                compact
                            />
                            <span class="text-ink">{{ plan(building) }}</span>
                            <span
                                v-if="period(building)"
                                class="text-ink-muted"
                                >{{ period(building) }}</span
                            >
                        </div>
                        <p v-else class="mt-2 text-sm text-ink-muted">
                            {{ t('organizations.no_subscription') }}
                        </p>
                    </li>
                </ul>
                <p
                    v-if="total > buildings.length"
                    class="mt-2 text-xs text-ink-muted"
                >
                    {{
                        t('organizations.buildings_more')
                            .replace(
                                '{shown}',
                                formatNumber(buildings.length, locale),
                            )
                            .replace('{total}', formatNumber(total, locale))
                    }}
                </p>
            </template>

            <div class="mt-5 flex flex-wrap justify-end gap-2">
                <button
                    v-if="canSwitch(organization)"
                    type="button"
                    class="ui-button ui-button-primary"
                    @click="switchInto"
                >
                    <ArrowRightLeft />
                    {{ t('organizations.switch_into') }}
                </button>
                <button
                    type="button"
                    class="ui-button"
                    @click="dialog?.close()"
                >
                    {{ t('module.close') }}
                </button>
            </div>
        </template>
    </FormDialog>
    <SubscribeDialog ref="subscribeDialog" @changed="refresh" />
    <SubscriptionStatusDialog ref="statusDialog" @changed="refresh" />
</template>
