<script setup lang="ts">
import { LogOut, MonitorSmartphone, Trash2 } from '@lucide/vue';
import { onMounted, ref, useTemplateRef } from 'vue';
import { readJson, writeJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDate } from '@/lib/format';

interface Session {
    id: number;
    client_type: string;
    device_kind: string;
    os_name: string | null;
    browser_name: string | null;
    ip_city: string | null;
    last_seen_at: string;
    current: boolean;
}

interface Device {
    id: string;
    client_type: string;
    platform: string;
    os_name: string | null;
    browser_name: string | null;
    device_name: string | null;
    last_seen_at: string | null;
}

// Where the user is signed in, and the devices they registered; signing
// out elsewhere (a session, or a device with its sessions). This session
// and device are left to the account menu's sign-out.
const { t, locale } = useLocale();
const { notify } = useToast();
const confirm = useTemplateRef('confirm');
const sessions = ref<Session[]>([]);
const devices = ref<Device[]>([]);
const state = ref<'loading' | 'ready' | 'error'>('loading');

async function load(): Promise<void> {
    try {
        const [sessionList, deviceList] = await Promise.all([
            readJson('/api/v1/me/sessions') as Promise<{ data: Session[] }>,
            readJson('/api/v1/me/devices') as Promise<{ data: Device[] }>,
        ]);
        sessions.value = sessionList.data;
        devices.value = deviceList.data;
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}

function describe(row: {
    os_name: string | null;
    browser_name: string | null;
}): string {
    return (
        [row.browser_name, row.os_name].filter(Boolean).join(' · ') ||
        t('profile.unknown_device')
    );
}

async function signOut(session: Session): Promise<void> {
    const confirmed = await confirm.value?.ask({
        title: t('profile.sign_out_session'),
        message: t('profile.sign_out_session_message').replace(
            '{device}',
            describe(session),
        ),
        confirm: t('auth.sign_out'),
        danger: true,
    });
    if (!confirmed) {
        return;
    }
    await run(() =>
        writeJson(`/api/v1/me/sessions/${session.id}`, {}, 'DELETE'),
    );
}

async function removeDevice(device: Device): Promise<void> {
    const confirmed = await confirm.value?.ask({
        title: t('profile.remove_device'),
        message: t('profile.remove_device_message').replace(
            '{device}',
            device.device_name ?? describe(device),
        ),
        confirm: t('profile.remove_device'),
        danger: true,
    });
    if (!confirmed) {
        return;
    }
    await run(() => writeJson(`/api/v1/me/devices/${device.id}`, {}, 'DELETE'));
}

async function run(action: () => Promise<unknown>): Promise<void> {
    try {
        await action();
        notify(t('profile.signed_out_elsewhere'));
        await load();
    } catch {
        notify(t('module.save_failed'), 'danger');
    }
}

onMounted(load);
</script>

<template>
    <DashboardPanel
        :title="t('profile.sessions_title')"
        :subtitle="t('profile.sessions_detail')"
    >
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
        <div v-else class="grid gap-4 px-4 pb-4">
            <ul class="grid gap-2" :aria-label="t('profile.sessions_title')">
                <li
                    v-for="session in sessions"
                    :key="session.id"
                    class="flex items-center gap-3 rounded-control border border-line p-3"
                >
                    <MonitorSmartphone class="shrink-0 text-ink-muted" />
                    <div class="min-w-0 grow">
                        <p class="truncate text-sm font-medium text-ink">
                            {{ describe(session) }}
                        </p>
                        <p class="truncate text-xs text-ink-muted">
                            {{
                                [
                                    session.ip_city,
                                    formatDate(
                                        session.last_seen_at,
                                        locale,
                                        true,
                                    ),
                                ]
                                    .filter(Boolean)
                                    .join(' · ')
                            }}
                        </p>
                    </div>
                    <UiBadge v-if="session.current" tone="info">{{
                        t('profile.this_session')
                    }}</UiBadge>
                    <button
                        v-else
                        type="button"
                        class="table-action"
                        :title="t('profile.sign_out_session')"
                        :aria-label="
                            t('profile.sign_out_session') +
                            ': ' +
                            describe(session)
                        "
                        @click="signOut(session)"
                    >
                        <LogOut />
                    </button>
                </li>
            </ul>
            <h3 class="text-sm font-semibold text-ink">
                {{ t('profile.devices_title') }}
            </h3>
            <ul class="grid gap-2" :aria-label="t('profile.devices_title')">
                <li
                    v-for="device in devices"
                    :key="device.id"
                    class="flex items-center gap-3 rounded-control border border-line p-3"
                >
                    <MonitorSmartphone class="shrink-0 text-ink-muted" />
                    <div class="min-w-0 grow">
                        <p class="truncate text-sm font-medium text-ink">
                            {{ device.device_name ?? describe(device) }}
                        </p>
                        <p class="truncate text-xs text-ink-muted">
                            {{
                                device.last_seen_at
                                    ? formatDate(
                                          device.last_seen_at,
                                          locale,
                                          true,
                                      )
                                    : ''
                            }}
                        </p>
                    </div>
                    <button
                        type="button"
                        class="table-action hover:text-danger"
                        :title="t('profile.remove_device')"
                        :aria-label="
                            t('profile.remove_device') +
                            ': ' +
                            (device.device_name ?? describe(device))
                        "
                        @click="removeDevice(device)"
                    >
                        <Trash2 />
                    </button>
                </li>
                <li v-if="!devices.length" class="text-sm text-ink-muted">
                    {{ t('module.empty') }}
                </li>
            </ul>
        </div>
        <ConfirmDialog ref="confirm" title-id="profile-confirm-title" />
    </DashboardPanel>
</template>
