<script setup lang="ts">
import { Laptop, MonitorSmartphone, Smartphone, Users } from '@lucide/vue';
import {
    computed,
    onMounted,
    onUnmounted,
    ref,
    useTemplateRef,
    watchEffect,
} from 'vue';
import { readJson } from '@/api/client';
import StatCard from '@/components/app/dashboard/StatCard.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber, formatRelativeTime } from '@/lib/format';
import { serverTableSource } from '@/lib/tableQuery';

interface ActiveSession {
    id: number;
    user: { id: string; name: string; email: string } | null;
    client_type: string;
    device_kind: string;
    os_name: string | null;
    browser_name: string | null;
    ip_city: string | null;
    ip_country: string | null;
    started_at: string;
    last_seen_at: string;
    online: boolean;
    current: boolean;
}

interface Figures {
    open_sessions: number;
    online_sessions: number;
    online_users: number;
    online_minutes: number;
    devices: Record<string, number>;
}

// Active users: who is signed in to the request's organization now
// (membership.view). Read-only: a member is signed out by suspending their
// membership in Users and roles. Refreshes every minute.
const REFRESH_MS = 60_000;
const { t, locale } = useLocale();
const listing = useTemplateRef('listing');
const figures = ref<Figures | null>(null);
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | undefined;

watchEffect(() => {
    document.title = t('navigation.active_users') + ' - GasFlow';
});

async function loadFigures(): Promise<void> {
    try {
        const payload = (await readJson(
            '/api/v1/tenancy/active-session-counts',
        )) as { data: Figures };
        figures.value = payload.data;
    } catch {
        figures.value = null;
    }
}

async function refresh(): Promise<void> {
    now.value = Date.now();
    await Promise.all([loadFigures(), listing.value?.reload()]);
}

onMounted(() => {
    void loadFigures();
    timer = setInterval(() => void refresh(), REFRESH_MS);
});
onUnmounted(() => clearInterval(timer));

const tiles = computed(() => {
    const value = figures.value;
    const count = (n: number | undefined) =>
        value ? formatNumber(n ?? 0, locale.value) : '–';
    return [
        {
            label: t('active_users.online_users'),
            value: count(value?.online_users),
            note: value
                ? t('active_users.online_note').replace(
                      '{minutes}',
                      formatNumber(value.online_minutes, locale.value),
                  )
                : undefined,
            icon: Users,
        },
        {
            label: t('active_users.open_sessions'),
            value: count(value?.open_sessions),
            icon: MonitorSmartphone,
        },
        {
            label: t('active_users.computers'),
            value: count(value?.devices.desktop),
            icon: Laptop,
        },
        {
            label: t('active_users.phones'),
            value: count(
                (value?.devices.mobile ?? 0) + (value?.devices.tablet ?? 0),
            ),
            icon: Smartphone,
        },
    ];
});

const source = serverTableSource(
    '/api/v1/tenancy/active-sessions',
    (item) => item as ActiveSession,
);

function device(row: ActiveSession): string {
    return (
        [row.browser_name, row.os_name].filter(Boolean).join(' · ') ||
        t('profile.unknown_device')
    );
}

function place(row: ActiveSession): string {
    return [row.ip_city, row.ip_country].filter(Boolean).join(', ');
}

function ago(value: string): string {
    return formatRelativeTime(value, locale.value, now.value);
}

const columns = computed<TableColumn<ActiveSession>[]>(() => [
    {
        key: 'name',
        label: t('users.name'),
        value: (row) => row.user?.name ?? '',
        sortable: true,
    },
    {
        key: 'email',
        label: t('users.email'),
        value: (row) => row.user?.email ?? '',
    },
    { key: 'device', label: t('active_users.device'), value: device },
    { key: 'place', label: t('active_users.place'), value: place },
    {
        key: 'last_seen_at',
        label: t('active_users.last_seen'),
        value: (row) => ago(row.last_seen_at),
        sortable: true,
    },
    {
        key: 'started_at',
        label: t('active_users.signed_in'),
        value: (row) => ago(row.started_at),
        sortable: true,
    },
]);
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="active-users.csv"
        :title="t('navigation.active_users')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-label="(row) => row.user?.name ?? ''"
    >
        <template #intro>
            <p class="text-sm text-ink-muted">{{ t('active_users.intro') }}</p>
            <dl class="grid grid-cols-2 gap-3.5 xl:grid-cols-4">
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
        <template #row-actions="{ row }">
            <UiBadge v-if="row.current" tone="info" class="whitespace-nowrap">{{
                t('active_users.this_session')
            }}</UiBadge>
            <UiBadge
                v-else
                :tone="row.online ? 'success' : 'muted'"
                class="whitespace-nowrap"
                >{{
                    row.online
                        ? t('active_users.online')
                        : t('active_users.idle')
                }}</UiBadge
            >
        </template>
    </ModuleListing>
</template>
